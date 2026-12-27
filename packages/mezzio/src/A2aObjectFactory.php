<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use DateTimeImmutable;
use A2aForge\Core\ArtifactJsonCodec;
use A2aForge\Core\Artifact;
use A2aForge\Core\Message;
use A2aForge\Core\MessageJsonCodec;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\A2aError;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\Role;
use Throwable;

use function is_array;
use function is_string;
use function sprintf;
use function strtoupper;
use function trim;

/**
 * Builds A2A protocol objects (Task, Message, Part, Artifact) and parses
 * incoming protocol objects.
 *
 * v1.0 uses member-name discriminators: a Part is `{"text": ...}` or
 * `{"raw": ...}` / `{"url": ...}` / `{"data": ...}`. The v0.3 `kind` field
 * must not be emitted (spec appendix A.2.1).
 */
final readonly class A2aObjectFactory
{
    /**
     * Task carrying a native execution result (handler path). Artifacts
     * already on the result win; otherwise the synthetic `result` artifact
     * is produced.
     *
     * @return array<string, mixed>
     */
    public function taskFromExecutionResult(
        ExecutionResult $result,
        ?DateTimeImmutable $timestamp = null,
        bool $includeArtifacts = true,
    ): array {
        $state = $result->state;

        $task = [
            'id'        => $result->taskId,
            'contextId' => $result->contextId,
            'status'    => [
                'state'     => $state->value,
                'timestamp' => ($timestamp ?? new DateTimeImmutable())->format('Y-m-d\TH:i:s.v\Z'),
            ],
        ];

        if ($result->messages !== null && $result->messages !== []) {
            $task['status']['message'] = MessageJsonCodec::encode($result->messages[0]);
        } elseif ($state === TaskState::Failed) {
            $error = $result->error?->getMessage();
            $task['status']['message'] = $this->agentMessage(
                $result->contextId,
                $result->taskId,
                $error !== null && $error !== '' ? $error : 'Task failed.',
            );
        } else {
            $task['status']['message'] = $this->agentMessage($result->contextId, $result->taskId, $result->text());
        }

        if ($includeArtifacts) {
            if ($result->artifacts !== null && $result->artifacts !== []) {
                $task['artifacts'] = self::artifactsToArray($result->artifacts);
            } elseif ($state === TaskState::Completed && $result->text() !== '') {
                $task['artifacts'] = [[
                    'artifactId' => $result->taskId,
                    'name'       => 'result',
                    'parts'      => [$this->textPart($result->text())],
                ]];
            }
        }

        if ($result->metadata !== []) {
            $task['metadata'] = $result->metadata;
        }

        return $task;
    }

    /**
     * Serialize the first result Message for immediate SendMessage responses.
     *
     * @return array<string, mixed>|null
     */
    public function messageFromExecutionResult(ExecutionResult $result, string $taskId): ?array
    {
        if ($result->messages === null) {
            return null;
        }

        if ($result->messages === []) {
            return null;
        }

        $message = $result->messages[0];
    // Immediate agent response: the wire role is always ROLE_AGENT
    // (mirrors the original A2aObjectFactory behaviour).
        $agentMessage = new Message(
            messageId: $message->messageId,
            role: Role::Agent,
            parts: $message->parts,
            contextId: $message->contextId,
            taskId: $result->taskId,
            metadata: $message->metadata,
            extensions: $message->extensions,
            referenceTaskIds: $message->referenceTaskIds,
        );

        return MessageJsonCodec::encode($agentMessage);
    }

    /**
     * Task snapshot for a durable task, per spec 4.1.1.
     *
     * Differs from taskFromResult() in two ways that matter to a polling
     * client: the timestamp is the task's real updated time rather than "now",
     * so a client can tell whether it has seen a change; and a task that has
     * not finished carries no artifact, because there is no answer yet.
     *
     * @return array<string, mixed>
     */
    public function taskFromRecord(TaskRecord $record, bool $includeArtifacts = true): array
    {
        $state = $record->state;

        $task = [
            'id'        => $record->taskId,
            'contextId' => $record->contextId,
            'status'    => [
                'state'     => $state->value,
                'timestamp' => $this->timestamp($record->updatedAt),
            ],
        ];

        $text = $record->text;
        if ($record->error !== null && $record->error !== '') {
            $text = $record->error;
        }

        if ($text !== '') {
            $task['status']['message'] = $this->agentMessage($record->contextId, $record->taskId, $text);
        }

        if ($includeArtifacts) {
            if ($record->artifacts !== null && $record->artifacts !== []) {
                $task['artifacts'] = self::artifactsToArray($record->artifacts);
            } elseif ($state === TaskState::Completed && $record->text !== '') {
                $task['artifacts'] = [[
                    'artifactId' => $record->taskId,
                    'name'       => 'result',
                    'parts'      => [$this->textPart($record->text)],
                ]];
            }
        }

        if ($record->metadata instanceof \stdClass || (is_array($record->metadata) && $record->metadata !== [])) {
            $task['metadata'] = $record->metadata;
        }

        return $task;
    }

    /**
     * @param list<Artifact>|list<array<string, mixed>> $artifacts
     *
     * @return list<array<string, mixed>>
     */
    private static function artifactsToArray(array $artifacts): array
    {
        $encoded = [];

        foreach ($artifacts as $artifact) {
            if ($artifact instanceof Artifact) {
                $encoded[] = ArtifactJsonCodec::encode($artifact);
                continue;
            }

            if (is_array($artifact)) {
                $encoded[] = ArtifactJsonCodec::encode(ArtifactJsonCodec::decode($artifact));
            }
        }

        return $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    public function agentMessage(string $contextId, string $taskId, string $text): array
    {
        return [
            'messageId' => $this->messageId(),
            'contextId' => $contextId,
            'taskId'    => $taskId,
            'role'      => A2aProtocol::ROLE_AGENT,
            'parts'     => [$this->textPart($text)],
        ];
    }

    /**
     * Render a CORE message as a wire Message, preserving every part
     * verbatim (text, file and data parts are already spec-shaped
     * arrays at the CORE layer). The role is mapped onto the protocol
     * vocabulary the same way the clients map outbound roles: agent
     * roles become ROLE_AGENT, everything else ROLE_USER.
     *
     * @return array<string, mixed>
     */
    public function wireMessage(Message $message, string $taskId): array
    {
        $wire = [
            'messageId' => $message->messageId,
            'contextId' => $message->contextId,
            'role'      => self::wireRole($message->role),
            'parts'     => $message->parts,
        ];

        if ($taskId !== '') {
            $wire['taskId'] = $taskId;
        }

        if ($message->metadata !== []) {
            $wire['metadata'] = $message->metadata;
        }

        return $wire;
    }

    private static function wireRole(string $role): string
    {
        return match (strtoupper($role)) {
            'AGENT', A2aProtocol::ROLE_AGENT => A2aProtocol::ROLE_AGENT,
            default => A2aProtocol::ROLE_USER,
        };
    }

    /**
     * @return array{text: string}
     */
    public function textPart(string $text): array
    {
        return ['text' => $text];
    }

    /**
     * Initial Task snapshot that opens a stream (spec 3.1.2: "The stream MUST
     * begin with the Task object").
     *
     * @return array<string, mixed>
     */
    public function initialTask(string $taskId, string $contextId): array
    {
        return [
            'id'        => $taskId,
            'contextId' => $contextId,
            'status'    => [
                'state'     => TaskState::Submitted->value,
                'timestamp' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v\Z'),
            ],
        ];
    }

    /**
     * TaskStatusUpdateEvent (spec 4.2.1).
     *
     * Emits only the spec-defined fields (taskId, contextId, status). A
     * "final" flag is intentionally NOT emitted: it is not part of the
     * TaskStatusUpdateEvent schema (the terminal state is conveyed by the
     * status state itself), and extra properties are rejected by strict
     * validators. Clients detect the end of the stream from the terminal
     * state (e.g. COMPLETED/FAILED/CANCELED/REJECTED).
     *
     * @return array<string, mixed>
     */
    public function statusUpdate(
        string $taskId,
        string $contextId,
        TaskState $state,
        ?DateTimeImmutable $timestamp = null,
    ): array {
        return [
            'taskId'    => $taskId,
            'contextId' => $contextId,
            'status'    => [
                'state'     => $state->value,
                'timestamp' => ($timestamp ?? new DateTimeImmutable())->format('Y-m-d\TH:i:s.v\Z'),
            ],
        ];
    }

    /**
     * Extract the text of an incoming A2A Message (spec 4.1.4 / 4.1.6).
     *
     * Only text parts are supported; other part kinds raise
     * ContentTypeNotSupportedError per spec 3.1.1.
     *
     * @param array<array-key, mixed> $message
     * @throws A2aError
     */
    public function textFromMessage(array $message): string
    {
        $parts = $message['parts'] ?? null;

        if (! is_array($parts) || $parts === []) {
            throw A2aError::invalidParams('Message must contain a non-empty "parts" array.');
        }

        $text = '';
        foreach ($parts as $part) {
            if (! is_array($part)) {
                continue;
            }

            /** @var mixed $textPart */
            $textPart = $part['text'] ?? null;

            if ($textPart === null) {
                throw A2aError::contentTypeNotSupported(sprintf(
                    'Unsupported part type. This agent only supports "%s" parts.',
                    A2aProtocol::MODE_TEXT,
                ));
            }

            $text .= is_string($textPart) ? $textPart : '';
        }

        if (trim($text) === '') {
            throw A2aError::invalidParams('Message text must not be empty.');
        }

        return $text;
    }

    private function messageId(): string
    {
        return Message::newId();
    }

    /**
     * Reuse a stored timestamp when there is one, so repeated GetTask calls
     * return an identical payload and a client can compare timestamps to detect
     * that nothing changed.
     */
    private function timestamp(string $stored): string
    {
        if ($stored === '') {
            return (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v\Z');
        }

        try {
            return (new DateTimeImmutable($stored))->format('Y-m-d\TH:i:s.v\Z');
        } catch (Throwable) {
            return (new DateTimeImmutable())->format('Y-m-d\TH:i:s.v\Z');
        }
    }
}
