<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class RawFilePart extends Part
{
    public function __construct(
        public readonly string $raw,
        ?array $metadata = null,
        ?string $filename = null,
        ?string $mediaType = null,
    ) {
        parent::__construct($metadata, $filename, $mediaType);
    }
}
