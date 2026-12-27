<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * A single chunk yielded by a streaming Ollama response.
 */
final readonly class OllamaStreamResponse
{
    public function __construct(
        public string $text,
        public bool $done = false,
        public array $raw = [],
    ) {
    }
}
