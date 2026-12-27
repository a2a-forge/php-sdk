<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * Optional task-store capability for ListTasks. Hosts feature-detect it so
 * existing TaskStoreInterface implementations and test doubles keep working.
 */
interface TaskListStoreInterface extends TaskStoreInterface
{
    public function listTasks(TaskListQuery $query): TaskListPage;
}
