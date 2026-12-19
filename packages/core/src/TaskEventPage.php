<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * One page of persisted execution events read by database-sequence
 * cursor (S0/G3). See {@see TaskEventCursorReaderInterface} for the
 * database-sequence vs execution-sequence distinction.
 */
final readonly class TaskEventPage
{
    /**
     * @param list<ExecutionEvent> $events Rehydrated normal events in
     *                                     ascending database-sequence
     *                                     order. Diagnostic rows are
     *                                     never included.
     * @param int $databaseCursor          Database sequence of the last
     *                                     row examined (including
     *                                     skipped diagnostic rows), or
     *                                     the caller's
     *                                     `afterDatabaseSequence` when
     *                                     no row was examined. Pass
     *                                     this back as the next cursor.
     */
    public function __construct(
        public array $events,
        public int $databaseCursor,
    ) {
    }
}
