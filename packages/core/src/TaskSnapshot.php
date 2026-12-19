<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * A task record together with the database-sequence cursor of the
 * latest persisted history row at the same consistent point (S0/G3).
 * See {@see TaskEventCursorReaderInterface}.
 */
final readonly class TaskSnapshot
{
    /**
     * @param TaskRecord $task           The task record as persisted at
     *                                   snapshot time.
     * @param int $databaseCursor        Database sequence of the latest
     *                                   persisted history row at snapshot
     *                                   time; `0` when the task has no
     *                                   history rows. Events persisted
     *                                   later have greater database
     *                                   sequences and are reachable via
     *                                   `eventsAfter($taskId, $databaseCursor, …)`.
     */
    public function __construct(
        public TaskRecord $task,
        public int $databaseCursor,
    ) {
    }
}
