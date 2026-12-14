<?php

declare(strict_types=1);

namespace A2aForge\Core;

use InvalidArgumentException;

/**
 * OPTIONAL capability: read a task's persisted execution events by a
 * store-assigned database sequence cursor (S0/G3).
 *
 * This is a persistence-read contract, not a streaming implementation:
 * it exposes no live notification, polling, or subscription mechanism.
 * Consumers (e.g. a future incremental delivery layer) combine
 * {@see snapshotWithCursor()} with repeated {@see eventsAfter()} calls.
 *
 * Two sequences exist and must not be conflated:
 *
 * - The **database sequence** is the per-task, gap-free, 1-based position
 *   of a persisted history row, assigned by the store at append time
 *   (SQLite `a2a_task_events.seq`; InMemoryTaskStore: 1-based history
 *   index). Cursor values in this contract are database sequences;
 *   `0` means "before the first row".
 * - The **execution sequence** is {@see ExecutionEvent::$sequence}, the
 *   per-execution monotonic counter assigned by the emitting service
 *   layer and persisted inside the event payload. Rehydrated events
 *   carry it unchanged; it may differ from the database sequence
 *   (restarts, resumed executions, diagnostic rows interleaved).
 *
 * Diagnostic history rows (see {@see TaskStoreInterface::appendDiagnostic()})
 * are never returned as events, but they occupy database sequence
 * positions and therefore advance the cursor: a page examines at most
 * `limit` rows *including* skipped diagnostic rows, and
 * {@see TaskEventPage::$databaseCursor} always moves past every row
 * examined. A consumer paging with the returned cursor can neither
 * stall on diagnostics nor skip normal events.
 *
 * Implementations must obtain snapshot and cursor from one consistent
 * point in the persisted history: given a snapshot cursor `S`, every
 * event persisted after the snapshot has a database sequence greater
 * than `S` and is returned by subsequent `eventsAfter($taskId, S, …)`
 * calls in ascending order — no gap is introduced by the snapshot
 * operation itself.
 */
interface TaskEventCursorReaderInterface
{
    /**
     * Read up to `limit` persisted history rows with database sequence
     * strictly greater than `afterDatabaseSequence`, ascending.
     *
     * @throws A2aError                  when the task does not exist
     *                                   (TASK_NOT_FOUND, as get()/history())
     * @throws InvalidArgumentException when `limit` < 1 or
     *                                   `afterDatabaseSequence` < 0
     */
    public function eventsAfter(string $taskId, int $afterDatabaseSequence, int $limit): TaskEventPage;

    /**
     * Read the current task record together with the database sequence
     * of the latest persisted history row, from one consistent point
     * in the persisted history. A task with no history rows yields
     * cursor `0`.
     *
     * The returned record carries the task's state fields; its
     * `history` property is NOT hydrated by this read (history is
     * served incrementally by {@see eventsAfter()} — that is the
     * point of the cursor contract), so consumers must not rely on
     * it here.
     *
     * @throws A2aError when the task does not exist (TASK_NOT_FOUND)
     */
    public function snapshotWithCursor(string $taskId): TaskSnapshot;
}
