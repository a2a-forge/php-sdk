<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

/**
 * One parsed Server-Sent Event. `$data` is the field-concatenated
 * payload with the trailing newline removed (SSE spec dispatch
 * rules); `$event`/`$id` carry the optional fields when present.
 * Comment blocks and empty blocks never produce events.
 */
final readonly class SseEvent
{
    public function __construct(
        public string $data,
        public ?string $event = null,
        public ?string $id = null,
    ) {
    }
}
