<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class TaskArtifactUpdateEvent
{
    public function __construct(
        public readonly string $taskId,
        public readonly string $contextId,
        public readonly Artifact $artifact,
        public readonly ?bool $append = null,
        public readonly ?bool $lastChunk = null,
        public readonly mixed $metadata = null,
    ) {
    }
}
