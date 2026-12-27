<?php

declare(strict_types=1);

namespace App\Llm;

/**
 * Immutable request for a streaming Ollama completion or chat call.
 */
final readonly class OllamaStreamRequest
{
    public function __construct(
        public string $model,
        public array $messages = [],
        public string $prompt = '',
        public float $temperature = 0.7,
        public int $maxTokens = 2048,
        public bool $stream = true,
        public array $options = [],
    ) {
    }

    public static function complete(
        string $prompt,
        string $model,
        float $temperature = 0.7,
        int $maxTokens = 2048,
        array $options = [],
    ): self {
        return new self(
            model: $model,
            prompt: $prompt,
            temperature: $temperature,
            maxTokens: $maxTokens,
            stream: true,
            options: $options,
        );
    }

    public static function chat(
        array $messages,
        string $model,
        float $temperature = 0.7,
        int $maxTokens = 2048,
        array $options = [],
    ): self {
        return new self(
            model: $model,
            messages: $messages,
            temperature: $temperature,
            maxTokens: $maxTokens,
            stream: true,
            options: $options,
        );
    }
}
