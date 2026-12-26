<?php

declare(strict_types=1);

namespace A2aForge\Core;

abstract class Part
{
    public function __construct(
        public readonly ?array $metadata = null,
        public readonly ?string $filename = null,
        public readonly ?string $mediaType = null,
    ) {
    }
}
