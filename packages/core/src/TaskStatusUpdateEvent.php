<?php
declare(strict_types=1);

namespace A2aForge\Core;

final class TaskStatusUpdateEvent
{
    public function __construct(
        public readonly string $taskId,
        public readonly string $contextId,
        public readonly TaskStatus $status,
        public readonly mixed $metadata = null,
    ) {
    }
}

