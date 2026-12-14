<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Support;

use A2aForge\Core\A2aError;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskEventCursorReaderInterface;
use A2aForge\Core\TaskEventPage;
use A2aForge\Core\TaskSnapshot;

/**
 * Configurable cursor reader for stream-factory edge tests: can
 * produce an endless busy backlog (one fresh event per page), report
 * the task as vanished from either read, or delegate to a real
 * in-memory store.
 */
final class StubCursorReader implements TaskEventCursorReaderInterface
{
    public bool $busyBacklog = false;

    public bool $eventsThrowNotFound = false;

    public bool $snapshotThrowsNotFound = false;

    public function __construct(
        private readonly InMemoryTaskStore $inner = new InMemoryTaskStore(),
    ) {
    }

    public function eventsAfter(string $taskId, int $afterDatabaseSequence, int $limit): TaskEventPage
    {
        if ($this->eventsThrowNotFound) {
            throw A2aError::taskNotFound($taskId);
        }

        if ($this->busyBacklog) {
            $cursor = $afterDatabaseSequence + 1;

            return new TaskEventPage([
                new ExecutionEvent(
                    $taskId,
                    'ctx-1',
                    ExecutionEventType::Message,
                    message: A2aMessage::text('tick ' . $cursor, 'ctx-1'),
                    sequence: $cursor,
                ),
            ], $cursor);
        }

        return $this->inner->eventsAfter($taskId, $afterDatabaseSequence, $limit);
    }

    public function snapshotWithCursor(string $taskId): TaskSnapshot
    {
        if ($this->snapshotThrowsNotFound) {
            throw A2aError::taskNotFound($taskId);
        }

        return $this->inner->snapshotWithCursor($taskId);
    }
}
