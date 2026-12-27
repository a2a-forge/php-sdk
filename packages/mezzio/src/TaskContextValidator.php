<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\A2aError;
use A2aForge\Core\TaskStoreInterface;

final class TaskContextValidator
{
    public static function assertMatches(TaskStoreInterface $tasks, string $taskId, ?string $contextId): void
    {
        if (! is_string($contextId) || $contextId === '') {
            return;
        }

        if (! $tasks->has($taskId)) {
            return;
        }

        $existing = $tasks->get($taskId);
        if ($contextId !== $existing->contextId) {
            throw A2aError::invalidParams('contextId does not match the task.');
        }
    }
}
