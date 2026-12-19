<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * Native task persistence port (E1 D7/D8, promoted E2 §3).
 *
 * Same operational shape as the legacy store port (claim/lease/heartbeat/
 * cancel/purge, transactional claiming, at-least-once worker semantics) but
 * speaks native types on the way in: {@see ExecutionResult} and
 * {@see A2aTaskState}, and returns the grouped native {@see TaskRecord}.
 * It does not extend any host-specific store contract.
 */
interface TaskStoreInterface
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function create(
        string $taskId,
        string $contextId,
        string $agentId,
        string $input,
        ?string $messageId = null,
        array $metadata = [],
    ): void;

    public function get(string $taskId): TaskRecord;

    public function has(string $taskId): bool;

    /**
     * @return list<TaskRecord>
     */
    public function all(int $limit = 50, string $after = ''): array;

    public function saveResult(ExecutionResult $result, string $agentId): TaskRecord;

    public function findByMessageId(string $messageId): ?TaskRecord;

    public function transition(string $taskId, A2aTaskState $next, string $text = '', ?string $error = null): TaskRecord;

    public function appendEvent(string $taskId, ExecutionEvent $event): void;

    /**
     * Append a diagnostic history entry directly (E2 §2/§9): bypasses the
     * event sink and all lifecycle-listener notification, so a diagnostic
     * can never re-enter the listener whose failure it records. Implementations
     * must not notify listeners from this operation.
     *
     * @param array<string, mixed> $data
     */
    public function appendDiagnostic(string $taskId, string $type, array $data): void;

    public function requestCancel(string $taskId): TaskRecord;

    public function isCancelRequested(string $taskId): bool;

    public function claimNext(string $workerId, int $leaseSeconds = 60): ?TaskRecord;

    public function heartbeat(string $taskId, string $workerId, int $leaseSeconds = 60): bool;

    public function purgeExpiredTerminalTasks(int $retentionDays = 30): int;
}
