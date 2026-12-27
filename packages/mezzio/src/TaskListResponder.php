<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\TaskListPage;
use A2aForge\Core\TaskListQuery;
use A2aForge\Core\TaskListStoreInterface;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskStoreInterface;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function strcmp;

/**
 * Turns a ListTasks query into the JSON-RPC/HTTP+JSON response body.
 *
 * Stores implementing TaskListStoreInterface get filtered, cursor-paginated
 * results. Legacy stores that only expose all() are still served, but without
 * cursor pagination; real stores implement the new capability.
 */
final readonly class TaskListResponder
{
    /**
     * @return array{tasks: list<array<string, mixed>>, nextPageToken: string, pageSize: int, totalSize: int}
     */
    public static function respond(
        TaskStoreInterface $tasks,
        A2aObjectFactory $objects,
        TaskListQuery $query,
    ): array {
        $page = $tasks instanceof TaskListStoreInterface
            ? $tasks->listTasks($query)
            : self::legacyPage($tasks, $query);

        $tasks = array_map(
            static fn (TaskRecord $record): array => $objects->taskFromRecord(
                $record,
                includeArtifacts: $query->includeArtifacts,
            ),
            $page->tasks,
        );

        if ($query->includeArtifacts) {
            foreach ($tasks as &$task) {
                if (! array_key_exists('artifacts', $task)) {
                    $task['artifacts'] = [];
                }
            }
            unset($task);
        }

        return [
            'tasks'          => $tasks,
            'nextPageToken'  => $page->nextPageToken,
            'pageSize'       => $page->pageSize,
            'totalSize'      => $page->totalSize,
        ];
    }

    /**
     * @return TaskListPage
     */
    private static function legacyPage(TaskStoreInterface $tasks, TaskListQuery $query): TaskListPage
    {
        $matching = array_values(array_filter(
            $tasks->all(),
            static fn (TaskRecord $record): bool => TaskListQuery::matches($query, $record),
        ));

        usort(
            $matching,
            static fn (TaskRecord $a, TaskRecord $b): int => strcmp($b->updatedAt, $a->updatedAt)
                ?: strcmp($b->taskId, $a->taskId),
        );

        $total = count($matching);
        $page  = array_slice($matching, 0, $query->pageSize);
        $last  = $page === [] ? null : $page[count($page) - 1];

        return new TaskListPage(
            $page,
            $last === null ? '' : TaskListQuery::encodeCursor($last->updatedAt, $last->taskId),
            $query->pageSize,
            $total,
        );
    }
}
