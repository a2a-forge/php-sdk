<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * One page of ListTasks results plus the cursor for the next page.
 */
final readonly class TaskListPage
{
    /**
     * @param list<TaskRecord> $tasks
     */
    public function __construct(
        public array $tasks,
        public string $nextPageToken,
        public int $pageSize,
        public int $totalSize,
    ) {
    }
}
