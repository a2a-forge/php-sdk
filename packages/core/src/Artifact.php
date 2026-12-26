<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class Artifact
{
    /**
     * @param Part[] $parts
     * @param string[] $extensions
     */
    public function __construct(
        public readonly string $artifactId,
        public readonly array $parts,
        public readonly ?string $name = null,
        public readonly ?string $description = null,
        public readonly ?array $metadata = null,
        public readonly array $extensions = [],
    ) {
        if ($parts === []) {
            throw new \InvalidArgumentException('Artifact requires at least one part.');
        }
    }
}
