<?php

declare(strict_types=1);

namespace App\Factory;

use App\Agent\DemoLlmAgentExecutor;
use App\Llm\StreamingLlmClientInterface;
use Psr\Container\ContainerInterface;

/**
 * Creates the demo LLM agent executor backed by the streaming Ollama client.
 */
final class DemoLlmAgentExecutorFactory
{
    public function __invoke(ContainerInterface $container): DemoLlmAgentExecutor
    {
        $config  = $container->get('config');
        $section = $config['a2a-forge'] ?? [];
        $model   = $section['llm_model'] ?? $_ENV['OLLAMA_MODEL'] ?? 'gemma4:e4b-mlx';

        return new DemoLlmAgentExecutor(
            llm:   $container->get(StreamingLlmClientInterface::class),
            model: $model,
        );
    }
}
