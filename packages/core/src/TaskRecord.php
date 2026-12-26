<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\ArtifactJsonCodec;
use DateTimeImmutable;
use InvalidArgumentException;

use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function get_debug_type;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;

/**
 * The durable state of one unit of delegated work (E2 §3 grouped native record).
 *
 * Protocol view: taskId/contextId/input/state/text/error/artifacts/messageId.
 * Lease/work group (persistence mechanics, never protocol-serialized):
 * agentId/workerId/leaseExpiresAt/attempts/cancelRequestedAt/completedAt/model.
 * `history`/`metadata` are retained passthroughs. State is the native
 * {@see TaskState}; transitions are enforced against the §2 matrix.
 * Kernel conversions live in host adapter layers.
 *
 * Timestamps are ISO 8601 strings rather than DateTimeImmutable so a record can
 * round-trip through JSON and a database row without a serialisation format.
 */
final readonly class TaskRecord
{
    public const FORMAT = 'Y-m-d\TH:i:s.uP';

    /**
     * @param list<array{type: string, data: array<string, mixed>|object, at: string}> $history
     * @param array<string, mixed>|stdClass $metadata
     */
    public function __construct(
        public string $taskId,
        public string $contextId,
        public TaskState $state,
        public string $agentId,
        public string $input,
        public string $text = '',
        public ?string $error = null,
        public ?string $model = null,
        string $createdAt = '',
        string $updatedAt = '',
        public ?string $workerId = null,
        public ?string $leaseExpiresAt = null,
        public int $attempts = 0,
        public ?string $cancelRequestedAt = null,
        public ?string $messageId = null,
        public array $history = [],
        public mixed $metadata = [],
        public readonly ?string $completedAt = null,
        /** @var list<array<string, mixed>> Protocol artifacts carried by the latest result. */
        public array $artifacts = [],
    ) {
        if ($taskId === '') {
            throw new InvalidArgumentException('TaskRecord requires a non-empty taskId.');
        }

        if ($agentId === '') {
            throw new InvalidArgumentException('TaskRecord requires a non-empty agentId.');
        }

        // Timestamps are stamped here rather than left to callers. Both stores
        // order and page on created_at, and a claim takes the oldest runnable
        // task, so an empty timestamp would make ordering arbitrary instead of
        // merely imprecise.
        $this->createdAt = $createdAt !== '' ? $createdAt : self::now();
        $this->updatedAt = $updatedAt !== '' ? $updatedAt : $this->createdAt;
    }

    public readonly string $createdAt;

    public readonly string $updatedAt;

    public static function now(): string
    {
        return (new DateTimeImmutable())->format(self::FORMAT);
    }

    public function isTerminal(): bool
    {
        return $this->state->isTerminal();
    }

    /**
     * Whether $next is a legal transition from the current state (§2 matrix).
     */
    public function canTransitionTo(TaskState $next): bool
    {
        return $this->state->canTransitionTo($next);
    }

    public function isCancelable(): bool
    {
        return ! $this->isTerminal();
    }

    /**
     * Snapshot for the store to persist. Keeps the state machine honest: the
     * caller may only move a task along a transition the domain allows.
     */
    public function withState(
        TaskState $next,
        string $text = '',
        ?string $error = null,
    ): self {
        $this->state->assertCanTransitionTo($next);

        return $this->with(
            state: $next,
            text: $text,
            error: $error,
            updatedAt: self::now(),
            // A terminal task no longer holds a lease.
            workerId: $next->isTerminal() ? null : $this->workerId,
            leaseExpiresAt: $next->isTerminal() ? null : $this->leaseExpiresAt,
            // Retention expires a task on how long it has been finished, not on
            // how long ago it was submitted, so a task that ran for hours is not
            // deleted the moment it completes.
            completedAt: $next->isTerminal() ? self::now() : $this->completedAt,
        );
    }

    /**
     * Distinguishes "argument omitted, keep current" from "explicitly null".
     * Without it, `?? $this->workerId` would make it impossible to release a
     * lease, and a completed task would keep pointing at the worker that ran it.
     */
    private const UNSET = "\0a2a/unset\0";

    /**
     * @psalm-suppress ArgumentTypeCoercion $this->artifacts is array, but the
     * promoted constructor parameter documents it as list<array<string, mixed>>.
     * Psalm does not always pick up @var on promoted parameters for property
     * access. Runtime types are consistent.
     * @param array<string, mixed>|null $metadata
     * @param list<array{type: string, data: array<string, mixed>|object, at: string}>|null $history
     */
    public function with(
        ?TaskState $state = null,
        ?string $text = null,
        ?string $error = self::UNSET,
        ?string $model = self::UNSET,
        ?string $updatedAt = null,
        ?string $workerId = self::UNSET,
        ?string $leaseExpiresAt = self::UNSET,
        ?int $attempts = null,
        ?string $cancelRequestedAt = self::UNSET,
        ?string $messageId = self::UNSET,
        ?array $metadata = null,
        ?array $history = null,
        ?string $completedAt = self::UNSET,
        ?array $artifacts = null,
    ): self {
        return new self(
            $this->taskId,
            $this->contextId,
            $state ?? $this->state,
            $this->agentId,
            $this->input,
            $text ?? $this->text,
            self::pick($error, $this->error),
            self::pick($model, $this->model),
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
            self::pick($workerId, $this->workerId),
            self::pick($leaseExpiresAt, $this->leaseExpiresAt),
            $attempts ?? $this->attempts,
            self::pick($cancelRequestedAt, $this->cancelRequestedAt),
            self::pick($messageId, $this->messageId),
            $history ?? $this->history,
            $metadata ?? $this->metadata,
            self::pick($completedAt, $this->completedAt),
            $artifacts ?? $this->artifacts,
        );
    }

    private static function pick(?string $given, ?string $current): ?string
    {
        return $given === self::UNSET ? $current : $given;
    }

    /**
     * @param array{type: string, data: array<string, mixed>|object} $event
     */
    public function withEvent(array $event): self
    {
        $entry = [
            'type' => is_string($event['type'] ?? null) ? $event['type'] : 'event',
            'data' => is_array($event['data'] ?? null) ? $event['data'] : (object) ($event['data'] ?? []),
            'at'   => self::now(),
        ];

        return $this->with(history: [...$this->history, $entry], updatedAt: self::now());
    }

    /**
     * Advance to $target along the only legal path, so a caller holding a
     * submitted record can reach a terminal state without knowing the graph.
     * A no-op when the task is already terminal.
     */
    public function advanceTo(TaskState $target, string $text = '', ?string $error = null): self
    {
        if ($this->state === $target) {
            return $this;
        }

        $record = $this;

        // The state machine has no direct submitted/input_required -> completed
        // edge; both route through working. Step there first when a direct
        // transition is not allowed.
        if (! $this->state->canTransitionTo($target) && $this->state->canTransitionTo(TaskState::Working)) {
            $record = $record->withState(TaskState::Working);
        }

        return $record->withState($target, $text, $error);
    }

    /**
     * Build a record from a database row.
     *
     * Every column is read into a local before it is narrowed. A row arrives as
     * mixed from PDO, and `is_string($row['x']) ? $row['x'] : ''` does not
     * convince a static analyser that the second access is a string.
     *
     * @param array<array-key, mixed> $row
     *
     * @throws InvalidArgumentException When the persisted state is not a recognized value (F-01).
     */
    public static function fromRow(array $row): self
    {
        /** @var mixed $taskId */
        $taskId = $row['task_id'] ?? null;
        /** @var mixed $contextId */
        $contextId = $row['context_id'] ?? null;
        /** @var mixed $state */
        $state = $row['state'] ?? null;
        /** @var mixed $agentId */
        $agentId = $row['agent_id'] ?? null;
        /** @var mixed $input */
        $input = $row['input'] ?? null;
        /** @var mixed $text */
        $text = $row['text'] ?? null;
        /** @var mixed $error */
        $error = $row['error'] ?? null;
        /** @var mixed $model */
        $model = $row['model'] ?? null;
        /** @var mixed $createdAt */
        $createdAt = $row['created_at'] ?? null;
        /** @var mixed $updatedAt */
        $updatedAt = $row['updated_at'] ?? null;
        /** @var mixed $workerId */
        $workerId = $row['worker_id'] ?? null;
        /** @var mixed $leaseExpiresAt */
        $leaseExpiresAt = $row['lease_expires_at'] ?? null;
        /** @var mixed $attempts */
        $attempts = $row['attempts'] ?? null;
        /** @var mixed $cancelRequestedAt */
        $cancelRequestedAt = $row['cancel_requested_at'] ?? null;
        /** @var mixed $messageId */
        $messageId = $row['message_id'] ?? null;
        /** @var mixed $completedAt */
        $completedAt = $row['completed_at'] ?? null;

        return new self(
            is_string($taskId) ? $taskId : '',
            is_string($contextId) ? $contextId : '',
            self::parsePersistedState($state, is_string($taskId) ? $taskId : ''),
            is_string($agentId) ? $agentId : '',
            is_string($input) ? $input : '',
            is_string($text) ? $text : '',
            self::nullableString($error),
            self::nullableString($model),
            is_string($createdAt) ? $createdAt : '',
            is_string($updatedAt) ? $updatedAt : '',
            self::nullableString($workerId),
            self::nullableString($leaseExpiresAt),
            is_int($attempts) ? $attempts : 0,
            self::nullableString($cancelRequestedAt),
            self::nullableString($messageId),
            [],
            self::decodeMetadata($row['metadata'] ?? null),
            self::nullableString($completedAt),
            self::decodeArtifacts($row['artifacts'] ?? null),
        );
    }

    /**
     * Parse the persisted state vocabulary (F-01, E2 §4 dual-vocabulary reader):
     * native protocol values and legacy lowercase kernel values are both
     * accepted. Unknown or empty values are a data-integrity error — never
     * silently reinterpreted as a new submission or as a failure, because
     * either invention would rewrite history. The raw value is retained in
     * the exception message.
     *
     * @throws InvalidArgumentException
     */
    private static function parsePersistedState(mixed $state, string $taskId): TaskState
    {
        if (is_string($state) && $state !== '') {
            $native = TaskState::tryFrom($state);
            if ($native !== null) {
                return $native;
            }

            $legacy = match ($state) {
                'submitted'      => TaskState::Submitted,
                'working'        => TaskState::Working,
                'input_required' => TaskState::InputRequired,
                'completed'      => TaskState::Completed,
                'failed'         => TaskState::Failed,
                'canceled'       => TaskState::Canceled,
                default          => null,
            };

            if ($legacy !== null) {
                return $legacy;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Unknown persisted task state "%s" for task "%s".',
            is_string($state) ? $state : get_debug_type($state),
            $taskId,
        ));
    }

    /**
     * A database text column, where '' and null both mean "not set".
     */
    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeMetadata(mixed $raw): array
    {
        if ($raw instanceof \stdClass) {
            return (array) $raw;
        }

        if (is_array($raw)) {
            return $raw;
        }

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function decodeArtifacts(mixed $raw): array
    {
        if (is_array($raw)) {
            $decoded = [];
            foreach ($raw as $item) {
                if ($item instanceof Artifact) {
                    $decoded[] = $item;
                } elseif (is_array($item)) {
                    $decoded[] = ArtifactJsonCodec::decode($item);
                }
            }
            return array_values($decoded);
        }

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [];
        }

        $artifacts = [];
        foreach ($decoded as $item) {
            if (is_array($item)) {
                $artifacts[] = ArtifactJsonCodec::decode($item);
            }
        }
        return array_values($artifacts);
    }

    /**
     * Metadata is a free-form map, but the declared shape is string-keyed, so
     * non-string keys are dropped rather than silently widening the type.
     *
     * @param array<array-key, mixed> $map
     * @return array<string, mixed>
     */
    private static function stringKeys(array $map): array
    {
        $result = [];
        foreach ($map as $key => $value) {
            $result[(string) $key] = $value;
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        $metadata = $this->metadata;

        $isEmpty = is_array($metadata) ? $metadata === [] : ($metadata instanceof \stdClass && count(get_object_vars($metadata)) === 0);

        return [
            'task_id'             => $this->taskId,
            'context_id'          => $this->contextId,
            'state'               => $this->state->value,
            'agent_id'            => $this->agentId,
            'input'               => $this->input,
            'text'                => $this->text,
            'error'               => $this->error,
            'model'               => $this->model,
            'created_at'          => $this->createdAt,
            'updated_at'          => $this->updatedAt,
            'worker_id'           => $this->workerId,
            'lease_expires_at'    => $this->leaseExpiresAt,
            'attempts'            => $this->attempts,
            'cancel_requested_at' => $this->cancelRequestedAt,
            'message_id'          => $this->messageId,
            'completed_at'        => $this->completedAt,
            'metadata'            => $isEmpty ? null : json_encode($metadata),
            'artifacts'           => $this->artifacts === [] ? null : json_encode($this->artifacts),
        ];
    }
}
