<?php

declare(strict_types=1);

namespace App\Factory;

use App\Llm\OllamaStreamingClient;
use App\Llm\StreamingLlmClientInterface;
use Psr\Container\ContainerInterface;

/**
 * Creates the streaming Ollama client.
 *
 * Configuration is read from environment variables:
 *   - OLLAMA_BASE_URL   (default: http://localhost:11434)
 *   - OLLAMA_MODEL      (default: gemma4:e4b-mlx)
 *   - OLLAMA_API_KEY    (optional bearer token)
 */
final class OllamaStreamingClientFactory
{
    public function __invoke(ContainerInterface $container): StreamingLlmClientInterface
    {
        return new OllamaStreamingClient(
            baseUrl:     $_ENV['OLLAMA_BASE_URL'] ?? null,
            defaultModel: $_ENV['OLLAMA_MODEL'] ?? null,
            apiKey:      $_ENV['OLLAMA_API_KEY'] ?? null,
        );
    }
}
