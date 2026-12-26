<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class Task
{
    /**
     * @param Artifact[] $artifacts
     * @param Message[] $history
     */
    public function __construct(
        public readonly string $id,
        public readonly TaskStatus $status,
        public readonly ?string $contextId = null,
        public readonly array $artifacts = [],
        public readonly array $history = [],
        public readonly mixed $metadata = null,
    ) {
    }
}
