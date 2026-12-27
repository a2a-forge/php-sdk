<?php

declare(strict_types=1);

namespace App;

use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\TaskStoreInterface;
use App\Agent\DemoAgentExecutor;
use App\Agent\DemoLlmAgentExecutor;
use App\Factory\AgentCardProviderFactory;
use App\Factory\AgentExecutorFactory;
use App\Factory\DemoLlmAgentExecutorFactory;
use App\Factory\OllamaStreamingClientFactory;
use App\Factory\TaskStoreFactory;
use App\Llm\StreamingLlmClientInterface;

final class ConfigProvider
{
    /** @return array<string, mixed> */
    public function __invoke(): array
    {
        return [
                'dependencies' => [
                    'aliases' => [
                        AgentExecutorInterface::class => DemoAgentExecutor::class,
                    ],
                    'factories' => [
                    TaskStoreInterface::class          => TaskStoreFactory::class,
                    AgentCardProviderInterface::class  => AgentCardProviderFactory::class,
                    StreamingLlmClientInterface::class => OllamaStreamingClientFactory::class,
                    DemoLlmAgentExecutor::class        => DemoLlmAgentExecutorFactory::class,
                    DemoAgentExecutor::class           => AgentExecutorFactory::class,
                    ],
                ],
        ];
    }
}
