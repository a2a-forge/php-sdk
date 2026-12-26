<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Core\Artifact;
use A2aForge\Core\ArtifactJsonCodec;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\MessageJsonCodec;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use InvalidArgumentException;

use function array_values;
use function count;
use function is_array;
use function is_string;
use function substr;

/**
 * Protocol decoder for one A2A stream: turns decoded StreamResponse
 * frames into CORE execution events for the sink and accumulates
 * the latest {@see ExecutionResult}. Binding unwrapping (JSON-RPC
 * envelope vs bare REST object) happens in the clients before this
 * decoder sees a frame; transport SSE parsing happens below it.
 *
 * Mapping: `task` frames update the snapshot result only (no sink
 * event — the initial snapshot is state, not a transition);
 * `statusUpdate` becomes a StateChanged event; `artifactUpdate`
 * becomes an ArtifactUpdate event (append chunks merge into the
 * accumulated artifact by id); a lone `message` frame becomes a
 * Message event. Unknown future frame kinds are ignored (no event,
 * no state change) for forward compatibility; structurally invalid
 * frames raise {@see InvalidArgumentException}, which the clients
 * surface as an invalid-response Failed result.
 *
 * Unknown task states follow the blocking client's lossless
 * mapping: Failed result state plus bounded raw-state metadata.
 */
final class StreamFrameDecoder
{
    private const RAW_STATE_MAX_CHARS = 256;

    public string $taskId = '';

    public string $contextId = '';

    /** @var list<Message> */
    private array $messages = [];

    /** @var list<Artifact> */
    private array $artifacts = [];

    private ?ExecutionResult $snapshotResult = null;

    private ?TaskState $lastState = null;

    /** @var array<string, mixed> */
    private array $stateMetadata = [];

    private bool $terminal = false;

    private int $sequence = 0;

    public function __construct(string $fallbackTaskId = '', string $fallbackContextId = '')
    {
        $this->taskId    = $fallbackTaskId;
        $this->contextId = $fallbackContextId;
    }

    public function isTerminal(): bool
    {
        return $this->terminal;
    }

    public function lastResult(): ?ExecutionResult
    {
        return $this->snapshotResult ?? $this->accumulatedResult();
    }

    /**
     * @param array<array-key, mixed> $frame one StreamResponse payload
     *
     * @throws InvalidArgumentException When the frame is structurally invalid,
     *                                  or carries multiple mutually exclusive
     *                                  payload keys (task/statusUpdate/
     *                                  artifactUpdate/message).
     */
    public function apply(array $frame): ?ExecutionEvent
    {
        $recognized = [];
        foreach (['task', 'statusUpdate', 'artifactUpdate', 'message'] as $key) {
            if (isset($frame[$key]) && is_array($frame[$key])) {
                $recognized[] = $key;
            }
        }

        if (\count($recognized) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Stream frame carries multiple mutually exclusive payloads: %s.',
                implode(', ', $recognized),
            ));
        }

        if (\count($recognized) === 0) {
            if ($frame === []) {
                throw new InvalidArgumentException('Empty stream frame.');
            }

            return null; // forward-compatible: unknown fields only
        }

        return match ($recognized[0]) {
            'task'          => $this->applyTask($frame['task']),
            'statusUpdate'  => $this->applyStatus($frame['statusUpdate']),
            'artifactUpdate'=> $this->applyArtifact($frame['artifactUpdate']),
            'message'       => $this->applyMessage($frame['message']),
        };
    }

    /**
     * @param array<array-key, mixed> $task
     */
    private function applyTask(array $task): ?ExecutionEvent
    {
        $this->snapshotResult = $this->taskToResult($task);
        $this->lastState      = $this->snapshotResult->state;

        return null;
    }

    /**
     * @param array<array-key, mixed> $message
     */
    private function applyMessage(array $message): ExecutionEvent
    {
        $msg                 = MessageJsonCodec::decode($message);
        $this->messages[]    = $msg;
        $this->snapshotResult = null;
        $rawTaskId           = $message['taskId'] ?? null;
        $this->adoptIds(is_string($rawTaskId) ? $rawTaskId : null, $msg->contextId);

        return new ExecutionEvent(
            $this->taskId,
            $this->contextId,
            ExecutionEventType::Message,
            sequence: ++$this->sequence,
            message: $msg,
        );
    }

    /**
     * @param array<array-key, mixed> $update
     */
    private function applyStatus(array $update): ExecutionEvent
    {
        $this->adoptIds($update['taskId'] ?? null, $update['contextId'] ?? null);

        /** @var array<array-key, mixed> $status */
        $status = is_array($update['status'] ?? null) ? $update['status'] : [];

        [$state, $metadata] = $this->mapState($status);
        $this->lastState     = $state;
        $this->stateMetadata = $metadata;

        $message = null;
        if (is_array($status['message'] ?? null)) {
            $message          = MessageJsonCodec::decode($status['message']);
            $this->messages[] = $message;
        }
        $this->snapshotResult = null;

        // A frame is terminal only when the carried task state is
        // terminal. `final=true` on a non-terminal state is
        // contradictory and must not be misclassified as completion;
        // the stream instead ends as still-running (at EOF) or
        // continues on the next frame.
        if ($state?->isTerminal() === true) {
            $this->terminal = true;
        }

        return new ExecutionEvent(
            $this->taskId,
            $this->contextId,
            ExecutionEventType::StateChanged,
            state: $state,
            sequence: ++$this->sequence,
            message: $message,
            metadata: $metadata,
        );
    }

    /**
     * @param array<array-key, mixed> $update
     */
    private function applyArtifact(array $update): ExecutionEvent
    {
        $this->adoptIds($update['taskId'] ?? null, $update['contextId'] ?? null);

        /** @var array<array-key, mixed> $artifact */
        $artifact = is_array($update['artifact'] ?? null) ? $update['artifact'] : [];
        if ($artifact === []) {
            throw new InvalidArgumentException('Artifact update without artifact.');
        }

        $append = ($update['append'] ?? false) === true;
        $decodedArtifact = ArtifactJsonCodec::decode($artifact);
        $this->mergeArtifact($decodedArtifact, $append);
        $this->snapshotResult = null;

        return new ExecutionEvent(
            $this->taskId,
            $this->contextId,
            ExecutionEventType::ArtifactUpdate,
            sequence: ++$this->sequence,
            artifact: $decodedArtifact,
        );
    }

    /**
     * @param Artifact $artifact
     * @param bool     $append
     */
    private function mergeArtifact(Artifact $artifact, bool $append): void
    {
        $id = $artifact->artifactId;

        if ($id !== '') {
            foreach ($this->artifacts as $index => $existing) {
                if ($existing->artifactId === $id) {
                    if ($append) {
                        $this->artifacts[$index] = new Artifact(
                            artifactId: $existing->artifactId,
                            parts: [...$existing->parts, ...$artifact->parts],
                            name: $existing->name,
                            description: $existing->description,
                            metadata: $existing->metadata,
                            extensions: $existing->extensions,
                        );
                    } else {
                        $this->artifacts[$index] = $artifact;
                    }

                    return;
                }
            }
        }

        $this->artifacts[] = $artifact;
    }

    /**
     * Concatenated text of an artifact's text parts ('' when none).
     */
    private function artifactText(Artifact $artifact): string
    {
        $text = '';
        foreach ($artifact->parts as $part) {
            if ($part instanceof TextPart && is_string($part->text)) {
                $text .= $part->text;
            }
        }

        return $text;
    }

    /**
     * One derived message per artifact carrying text, in artifact
     * order. Derived at result-build time from the *current*
     * artifact list, so append chunks merge into one message and a
     * replacing artifact supersedes its predecessor's text instead
     * of accumulating stale chunks as separate messages.
     *
     * @return list<Message>
     */
    private function artifactMessages(): array
    {
        $messages = [];
        foreach ($this->artifacts as $artifact) {
            $text = $this->artifactText($artifact);
            if ($text !== '') {
                $messages[] = Message::text($text, $this->contextId);
            }
        }

        return $messages;
    }

    private function accumulatedResult(): ?ExecutionResult
    {
        if ($this->lastState === null && $this->taskId === '') {
            return null;
        }

        return new ExecutionResult(
            $this->taskId,
            $this->contextId,
            $this->lastState ?? TaskState::Submitted,
            [...$this->messages, ...$this->artifactMessages()],
            array_values($this->artifacts),
            null,
            $this->stateMetadata,
        );
    }

    /**
     * @param array<array-key, mixed> $task
     */
    private function taskToResult(array $task): ExecutionResult
    {
        $this->adoptIds($task['id'] ?? null, $task['contextId'] ?? null);

        /** @var array<array-key, mixed> $status */
        $status = is_array($task['status'] ?? null) ? $task['status'] : [];

        [$state, $metadata] = $this->mapState($status);
        $this->lastState     = $state;
        $this->stateMetadata = $metadata;

        $messages = [];
        if (is_array($status['message'] ?? null)) {
            $messages[] = MessageJsonCodec::decode($status['message']);
        }
        if (is_array($task['history'] ?? null)) {
            foreach ($task['history'] as $entry) {
                if (is_array($entry)) {
                    $messages[] = MessageJsonCodec::decode($entry);
                }
            }
        }

        $artifacts = [];
        if (is_array($task['artifacts'] ?? null)) {
            foreach ($task['artifacts'] as $artifact) {
                if (is_array($artifact) && is_array($artifact['parts'] ?? null) && $artifact['parts'] !== []) {
                    $artifacts[] = ArtifactJsonCodec::decode($artifact);
                }
            }
        }

        $this->messages  = $messages;
        $this->artifacts = array_values($artifacts);

        return new ExecutionResult($this->taskId, $this->contextId, $state, $messages, array_values($artifacts), null, $metadata);
    }

    /**
     * F-A9 state mapping, identical to the blocking client: every
     * recognised value (except `TASK_STATE_UNSPECIFIED`) maps
     * directly; missing, non-string and unknown values are lossy
     * and map to `Failed` with bounded raw-state metadata. The
     * result is never null: {@see ExecutionResult} requires a state.
     *
     * @param array<array-key, mixed> $status
     * @return array{0: TaskState, 1: array<string, mixed>}
     */
    private function mapState(array $status): array
    {
        $raw = $status['state'] ?? null;

        if (is_string($raw) && $raw !== '') {
            $state = TaskState::tryFrom($raw);
            if ($state !== null && $state !== TaskState::Unspecified) {
                return [$state, []];
            }

            $rawForMeta = substr($raw, 0, self::RAW_STATE_MAX_CHARS);
        } else {
            $rawForMeta = '<missing>';
        }

        return [TaskState::Failed, [
            'a2a.state_unmapped'   => true,
            'a2a.remote_state_raw' => $rawForMeta,
        ]];
    }

    private function adoptIds(mixed $taskId, mixed $contextId): void
    {
        if (is_string($taskId) && $taskId !== '') {
            $this->taskId = $taskId;
        }
        if (is_string($contextId) && $contextId !== '') {
            $this->contextId = $contextId;
        }
    }
}
