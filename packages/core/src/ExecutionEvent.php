<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\MessageJsonCodec;
use A2aForge\Core\TaskState;

use function is_array;
use function is_int;
use function is_string;
use function sprintf;

/**
 * One native execution event (E1, D7). Delivery is at-least-once: sinks must
 * tolerate duplicates; {@see $sequence} is monotonic per execution and is
 * assigned by the emitting service layer.
 */
final readonly class ExecutionEvent
{
    /**
     * @param Artifact|null $artifact Typed protocol Artifact for ArtifactUpdate events.
     * @param array<string, mixed> $metadata
     * @param bool                 $artifactAppend when true, `$artifact` is an append chunk of the artifact identified by its artifactId (A2A TaskArtifactUpdateEvent.append); meaningless for other event types
     * @param bool|null            $artifactLastChunk explicit lastChunk flag for ArtifactUpdate events; null (default) lets the wire translator derive it (`true` for a complete artifact, `false` for an append chunk)
     */
    public function __construct(
        public string $taskId,
        public string $contextId,
        public ExecutionEventType $type,
        public ?TaskState $state = null,
        public ?Message $message = null,
        public ?Artifact $artifact = null,
        public int $sequence = 0,
        public array $metadata = [],
        public bool $artifactAppend = false,
        public ?bool $artifactLastChunk = null,
    ) {
    }

    /**
     * Rehydrate one persisted history row into an execution event
     * (S0/G3). Rows are written by the stores' appendEvent path as
     * `{type, data}` where `data` carries `sequence`, `metadata` and
     * whichever of `state` / `message` (current) or `text` (legacy) /
     * `artifact` (+ optional `artifactAppend`/`artifactLastChunk`)
     * were present.
     *
     * Returns `null` for rows that are not normal execution events:
     * unknown/host types and every {@see ExecutionEventType::Diagnostic}
     * row (diagnostics are returned by no cursor read; they only
     * advance the database cursor — see
     * {@see TaskEventCursorReaderInterface}).
     *
     * Message recovery: rows written by current stores carry the full
     * message array under `message` (all parts, including file/data),
     * which is recovered verbatim. Legacy rows carry only `text` (the
     * plain text of the message, written before full-message
     * persistence); those recover as that text with a fresh message id
     * and the row's context — message id, role and non-text parts were
     * never persisted in such rows and are not fabricated.
     *
     * A row whose type IS a normal event type but whose payload is
     * malformed (missing/non-integer execution sequence, unparseable
     * state, non-string text, non-array message/artifact/metadata,
     * non-boolean artifact chunk flags) is store corruption and throws
     * rather than producing a valid-looking event from invented data.
     *
     * @param array<string, mixed> $data
     *
     * @throws A2aError INVALID_AGENT_RESPONSE on a malformed normal-event row
     */
    public static function fromPersistedRow(string $taskId, string $contextId, string $type, array $data): ?self
    {
        $eventType = ExecutionEventType::tryFrom($type);

        if ($eventType === null || $eventType === ExecutionEventType::Diagnostic) {
            return null;
        }

        $sequence = $data['sequence'] ?? null;
        if (! is_int($sequence)) {
            throw A2aError::invalidAgentResponse(sprintf(
                'Persisted "%s" event for task "%s" has no integer execution sequence.',
                $type,
                $taskId,
            ));
        }

        $metadata = $data['metadata'] ?? [];
        if (! is_array($metadata)) {
            throw A2aError::invalidAgentResponse(sprintf(
                'Persisted "%s" event for task "%s" has non-array metadata.',
                $type,
                $taskId,
            ));
        }

        $state = null;
        if (isset($data['state'])) {
            if (! is_string($data['state'])) {
                throw A2aError::invalidAgentResponse(sprintf(
                    'Persisted "%s" event for task "%s" has a non-string state.',
                    $type,
                    $taskId,
                ));
            }

            try {
                $state = TaskState::fromProtocolValue($data['state']);
            } catch (\InvalidArgumentException $e) {
                throw A2aError::invalidAgentResponse(sprintf(
                    'Persisted "%s" event for task "%s" has an unparseable state: %s',
                    $type,
                    $taskId,
                    $e->getMessage(),
                ));
            }
        }

        $message = null;
        if (isset($data['message'])) {
            if (! is_array($data['message'])) {
                throw A2aError::invalidAgentResponse(sprintf(
                    'Persisted "%s" event for task "%s" has non-array message.',
                    $type,
                    $taskId,
                ));
            }

            $message = MessageJsonCodec::decode($data['message']);
        } elseif (isset($data['text'])) {
            if (! is_string($data['text'])) {
                throw A2aError::invalidAgentResponse(sprintf(
                    'Persisted "%s" event for task "%s" has non-string text.',
                    $type,
                    $taskId,
                ));
            }

            $message = Message::text($data['text'], $contextId);
        }

        $artifact = null;
        if (isset($data['artifact'])) {
            if (! is_array($data['artifact'])) {
                throw A2aError::invalidAgentResponse(sprintf(
                    'Persisted "%s" event for task "%s" has a non-array artifact.',
                    $type,
                    $taskId,
                ));
            }

            $artifact = ArtifactJsonCodec::decode($data['artifact']);
        }

        $artifactAppend = $data['artifactAppend'] ?? false;
        if (! is_bool($artifactAppend)) {
            throw A2aError::invalidAgentResponse(sprintf(
                'Persisted "%s" event for task "%s" has non-boolean artifactAppend.',
                $type,
                $taskId,
            ));
        }

        $artifactLastChunk = $data['artifactLastChunk'] ?? null;
        if ($artifactLastChunk !== null && ! is_bool($artifactLastChunk)) {
            throw A2aError::invalidAgentResponse(sprintf(
                'Persisted "%s" event for task "%s" has non-boolean artifactLastChunk.',
                $type,
                $taskId,
            ));
        }

        return new self($taskId, $contextId, $eventType, $state, $message, $artifact, $sequence, $metadata, $artifactAppend, $artifactLastChunk);
    }

    public function withSequence(int $sequence): self
    {
        return new self(
            $this->taskId,
            $this->contextId,
            $this->type,
            $this->state,
            $this->message,
            $this->artifact,
            $sequence,
            $this->metadata,
            $this->artifactAppend,
            $this->artifactLastChunk,
        );
    }
}
