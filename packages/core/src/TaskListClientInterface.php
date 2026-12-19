<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * OPTIONAL capability: remote task listing (E1/D12).
 */
interface TaskListClientInterface
{
    /**
     * @return list<ExecutionResult>
     */
    public function listTasks(?string $contextId = null, int $pageSize = 50, ?string $pageToken = null): array;
}
