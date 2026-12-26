<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class DataPart extends Part
{
    public function __construct(
        public readonly mixed $data,
        ?array $metadata = null,
        ?string $filename = null,
        ?string $mediaType = null,
    ) {
        parent::__construct($metadata, $filename, $mediaType);
    }
}
