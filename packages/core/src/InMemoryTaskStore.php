<?php

declare(strict_types=1);

namespace A2aForge\Core;

use DateTimeImmutable;
use InvalidArgumentException;
use A2aForge\Core\A2aError;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskEventCursorReaderInterface;
use A2aForge\Core\TaskEventPage;
use A2aForge\Core\TaskListPage;
use A2aForge\Core\TaskListQuery;
use A2aForge\Core\TaskListStoreInterface;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskSnapshot;
use A2aForge\Core\TaskStoreInterface;
use Override;

use function array_filter;
use function array_merge;
use function array_slice;
use function array_values;
use function count;
use function is_array;
use function is_string;
use function max;
use function sprintf;
use function strcmp;
use function usort;

/**
 * Reference implementation of {@see TaskStoreInterface}.
 *
 * Single-process only: state dies with the request. It remains the default for
 * the synchronous path and for tests, and it defines the exact semantics
 * SqliteTaskStore must reproduce.
 */
final class InMemoryTaskStore implements TaskStoreInterface, TaskListStoreInterface, TaskEventCursorReaderInterface
{
    /** @var array<string, TaskRecord> */
    private array $tasks = [];

    public function __construct(
        private readonly int $leaseSeconds = 60,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[Override]
    public function create(
        string $taskId,
        string $contextId,
        string $agentId,
        string $input,
        ?string $messageId = null,
        array $metadata = [],
    ): void {
        $this->insert(new TaskRecord(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Submitted,
            agentId: $agentId,
            input: $input,
            messageId: $messageId,
            metadata: $metadata,
        ));
    }

    private function insert(TaskRecord $record): void
    {
        if (isset($this->tasks[$record->taskId])) {
            throw A2aError::invalidRequest(sprintf(
                'Task "%s" already exists.',
                $record->taskId,
            ));
        }

        $this->tasks[$record->taskId] = $record;
    }

    /**
     * @throws A2aError
     */
    #[Override]
    public function get(string $taskId): TaskRecord
    {
        if (! isset($this->tasks[$taskId])) {
            throw A2aError::taskNotFound($taskId);
        }

        return $this->tasks[$taskId];
    }

    #[Override]
    public function has(string $taskId): bool
    {
        return isset($this->tasks[$taskId]);
    }

    /**
     * @return list<TaskRecord>
     */
    #[Override]
    public function all(int $limit = 50, string $after = ''): array
    {
        $records = array_values($this->tasks);

        usort($records, static fn (TaskRecord $a, TaskRecord $b): int => strcmp($a->createdAt, $b->createdAt));

        if ($after !== '') {
            $records = array_values(array_filter(
                $records,
                static fn (TaskRecord $r): bool => strcmp($r->createdAt, $after) > 0,
            ));
        }

        return $limit > 0 ? array_slice($records, 0, $limit) : $records;
    }

    #[Override]
    public function listTasks(TaskListQuery $query): TaskListPage
    {
        $matching = array_values(array_filter(
            $this->tasks,
            static fn (TaskRecord $record): bool => TaskListQuery::matches($query, $record),
        ));

        usort(
            $matching,
            static fn (TaskRecord $a, TaskRecord $b): int => strcmp($b->updatedAt, $a->updatedAt)
                ?: strcmp($b->taskId, $a->taskId),
        );

        $total  = count($matching);
        $cursor = $query->pageToken === null ? null : TaskListQuery::decodeCursor($query->pageToken);

        if ($cursor !== null) {
            $matching = array_values(array_filter(
                $matching,
                static fn (TaskRecord $record): bool => TaskListQuery::afterCursor($record, $cursor),
            ));
        }

        $page = array_slice($matching, 0, $query->pageSize);
        $last = $page === [] ? null : $page[count($page) - 1];
        $hasMore = count($matching) > count($page);

        return new TaskListPage(
            $page,
            $hasMore && $last !== null
                ? TaskListQuery::encodeCursor($last->updatedAt, $last->taskId)
                : '',
            $query->pageSize,
            $total,
        );
    }

    #[Override]
    public function saveResult(ExecutionResult $result, string $agentId): TaskRecord
    {
        if (! isset($this->tasks[$result->taskId])) {
            $record = new TaskRecord(
                taskId: $result->taskId,
                contextId: $result->contextId,
                state: $result->state,
                agentId: $agentId,
                input: '',
                text: $result->text(),
                error: $result->error?->getMessage(),
                metadata: $result->metadata,
                completedAt: $result->state->isTerminal() ? TaskRecord::now() : null,
                artifacts: $result->artifacts ?? [],
            );
        } else {
            $current = $this->tasks[$result->taskId];
            if ($current->isTerminal()) {
                return $current;
            }

            // E2 §1: merge the result metadata delta into the record on save.
            $currentArray = self::metadataToArray($current->metadata);
            $resultArray  = self::metadataToArray($result->metadata);
            $mergedMetadata = array_merge($currentArray, $resultArray);
            $record = $current
                ->advanceTo($result->state, $result->text(), $result->error?->getMessage())
                ->with(metadata: $mergedMetadata, artifacts: $result->artifacts !== [] ? $result->artifacts : $current->artifacts);
        }

        $this->tasks[$record->taskId] = $record;

        return $record;
    }

    #[Override]
    public function findByMessageId(string $messageId): ?TaskRecord
    {
        foreach ($this->tasks as $record) {
            if ($record->messageId === $messageId) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @throws A2aError
     */
    #[Override]
    public function transition(string $taskId, TaskState $next, string $text = '', ?string $error = null): TaskRecord
    {
        $current = $this->get($taskId);
        $updated = $current->withState($next, $text, $error);

        $this->tasks[$taskId] = $updated;

        return $updated;
    }

    #[Override]
    public function appendEvent(string $taskId, ExecutionEvent $event): void
    {
        if ($event->type === ExecutionEventType::Diagnostic) {
            $rawType = $event->metadata['raw_type'] ?? null;
            $rawData = $event->metadata['data'] ?? null;

            $this->appendEventRow(
                $taskId,
                is_string($rawType) && $rawType !== '' ? $rawType : 'diagnostic',
                is_array($rawData) ? $rawData : [],
            );

            return;
        }

        $data = ['sequence' => $event->sequence, 'metadata' => $event->metadata];

        if ($event->state !== null) {
            $data['state'] = $event->state->value;
        }

        if ($event->message !== null) {
            // Full message (all parts) for current readers; `text` kept so
            // older readers that only recover plain text keep working.
            $data['message'] = $event->message->toArray();
            $data['text']    = $event->message->plainText();
        }

        if ($event->artifact !== null) {
            $data['artifact'] = \A2aForge\Core\ArtifactJsonCodec::encode($event->artifact);
            if ($event->artifactAppend) {
                $data['artifactAppend'] = true;
            }
            if ($event->artifactLastChunk !== null) {
                $data['artifactLastChunk'] = $event->artifactLastChunk;
            }
        }

        $this->appendEventRow($taskId, $event->type->value, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[Override]
    public function appendDiagnostic(string $taskId, string $type, array $data): void
    {
        $this->appendEventRow($taskId, $type, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @throws A2aError
     */
    private function appendEventRow(string $taskId, string $type, array $data): void
    {
        $this->tasks[$taskId] = $this->get($taskId)->withEvent(['type' => $type, 'data' => $data]);
    }

    /**
     * @throws A2aError
     */
    #[Override]
    public function requestCancel(string $taskId): TaskRecord
    {
        $current = $this->get($taskId);

        if ($current->isTerminal()) {
            throw A2aError::taskNotCancelable($taskId);
        }

        $now  = TaskRecord::now();
        $flag = $current->with(cancelRequestedAt: $now);

        // Nothing has picked it up yet, so cancel outright; otherwise leave the
        // terminal transition to the worker, which may be mid-execution. The flag
        // rides along because withState() preserves unlisted fields.
        $this->tasks[$taskId] = $current->state === TaskState::Submitted
            ? $flag->withState(TaskState::Canceled)
            : $flag;

        return $this->tasks[$taskId];
    }

    #[Override]
    public function isCancelRequested(string $taskId): bool
    {
        return $this->has($taskId) && $this->tasks[$taskId]->cancelRequestedAt !== null;
    }

    /**
     * The task's progress events in append order. Convenience accessor
     * beyond {@see TaskStoreInterface}, kept for tests and diagnostics.
     *
     * @return list<array{type: string, data: array<string, mixed>|object, at: string}>
     */
    public function history(string $taskId): array
    {
        return $this->has($taskId) ? $this->tasks[$taskId]->history : [];
    }

    /**
     * The database sequence of an in-memory history row is its 1-based
     * index in the record's append-ordered history — the exact
     * equivalent of the SQLite store's per-task `seq` column. The
     * rehydrated events keep their persisted execution sequence; the
     * page cursor advances by database sequence, diagnostic rows
     * included.
     *
     * @throws A2aError
     * @throws InvalidArgumentException
     */
    #[Override]
    public function eventsAfter(string $taskId, int $afterDatabaseSequence, int $limit): TaskEventPage
    {
        self::assertValidCursorRead($afterDatabaseSequence, $limit);

        $record  = $this->get($taskId);
        $history = $record->history;
        $total   = count($history);

        $events   = [];
        $cursor   = $afterDatabaseSequence;
        $examined = 0;

        for ($seq = $afterDatabaseSequence + 1; $seq <= $total && $examined < $limit; ++$seq) {
            $row = $history[$seq - 1];
            ++$examined;
            $cursor = $seq;

            $data = $row['data'] ?? [];
            $event = ExecutionEvent::fromPersistedRow(
                $taskId,
                $record->contextId,
                (string) ($row['type'] ?? ''),
                is_array($data) ? $data : [],
            );

            if ($event !== null) {
                $events[] = $event;
            }
        }

        return new TaskEventPage($events, $cursor);
    }

    /**
     * @throws A2aError
     */
    #[Override]
    public function snapshotWithCursor(string $taskId): TaskSnapshot
    {
        $record = $this->get($taskId);

        // Single-threaded in-memory state: record and history length are
        // read from the same immutable record value, so the snapshot and
        // its cursor are consistent by construction.
        return new TaskSnapshot($record, count($record->history));
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertValidCursorRead(int $afterDatabaseSequence, int $limit): void
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Cursor read limit must be at least 1.');
        }

        if ($afterDatabaseSequence < 0) {
            throw new InvalidArgumentException('Cursor must be at least 0.');
        }
    }

    #[Override]
    public function claimNext(string $workerId, int $leaseSeconds = 60): ?TaskRecord
    {
        $candidates = [];

        foreach ($this->tasks as $record) {
            if ($record->state === TaskState::Submitted) {
                $candidates[] = $record;
                continue;
            }

            if ($record->state !== TaskState::Working) {
                continue;
            }

            // A live lease blocks everyone, including the worker that holds it.
            // Re-claiming your own in-flight task would strand a worker on it
            // forever; restart recovery is the expired-lease path instead.
            if ($record->leaseExpiresAt === null || $this->isExpired($record->leaseExpiresAt)) {
                $candidates[] = $record;
            }
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static fn (TaskRecord $a, TaskRecord $b): int => strcmp($a->createdAt, $b->createdAt));

        $target   = $candidates[0];
        $leaseEnd = (new DateTimeImmutable())
            ->modify(sprintf('+%d seconds', $leaseSeconds))
            ->format(TaskRecord::FORMAT);

        $claimed = $target->with(
            state: TaskState::Working,
            workerId: $workerId,
            leaseExpiresAt: $leaseEnd,
            attempts: $target->attempts + 1,
            updatedAt: TaskRecord::now(),
        );

        $this->tasks[$target->taskId] = $claimed;

        return $claimed;
    }

    #[Override]
    public function heartbeat(string $taskId, string $workerId, int $leaseSeconds = 60): bool
    {
        if (! isset($this->tasks[$taskId])) {
            return false;
        }

        $current = $this->tasks[$taskId];

        if ($current->workerId !== $workerId || $current->isTerminal()) {
            return false;
        }

        $leaseEnd = (new DateTimeImmutable())
            ->modify(sprintf('+%d seconds', $leaseSeconds))
            ->format(TaskRecord::FORMAT);

        $this->tasks[$taskId] = $current->with(leaseExpiresAt: $leaseEnd, updatedAt: TaskRecord::now());

        return true;
    }

    #[Override]
    public function purgeExpiredTerminalTasks(int $retentionDays = 30): int
    {
        $cutoff = (new DateTimeImmutable())
            ->modify(sprintf('-%d days', max(1, $retentionDays)))
            ->format(TaskRecord::FORMAT);

        $expired = [];

        foreach ($this->tasks as $taskId => $record) {
            // Terminal states only, so a live task is never removed by cleanup
            // however long it has been running.
            if (! $record->state->isTerminal()) {
                continue;
            }

            $completedAt = $record->completedAt ?? $record->updatedAt;

            if ($completedAt < $cutoff) {
                $expired[] = $taskId;
            }
        }

        foreach ($expired as $taskId) {
            // History lives on the record itself, so dropping the record drops
            // its events with it and an event can never outlive its task.
            unset($this->tasks[$taskId]);
        }

        return count($expired);
    }

    private function isExpired(string $leaseExpiresAt): bool
    {
        $end = new DateTimeImmutable($leaseExpiresAt);

        return $end < new DateTimeImmutable();
    }

    /**
     * @return array<string, mixed>
     */
    private static function metadataToArray(mixed $metadata): array
    {
        if ($metadata instanceof \stdClass) {
            return get_object_vars($metadata);
        }

        return is_array($metadata) ? $metadata : [];
    }
}
