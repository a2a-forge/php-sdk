<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class TextPart extends Part
{
    public function __construct(
        public readonly string $text,
        ?array $metadata = null,
        ?string $filename = null,
        ?string $mediaType = null,
    ) {
        parent::__construct($metadata, $filename, $mediaType);
    }
}
