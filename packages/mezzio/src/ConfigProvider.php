<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Mezzio\Factory\AgentCardHandlerFactory;
use A2aForge\Mezzio\Factory\ConfigurableAgentCardProviderFactory;
use A2aForge\Mezzio\Factory\AgentServerFactory;
use A2aForge\Mezzio\Factory\JsonRpcHandlerFactory;
use A2aForge\Mezzio\Factory\RestHandlerFactory;
use A2aForge\Mezzio\Handler\AgentCardHandler;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Mezzio\Stream\SynchronousStreamingDriver;
use A2aForge\Mezzio\StreamingTaskDriverInterface;

/**
 * ConfigProvider for the A2A Forge Mezzio integration.
 *
 * Registers the composition root ({@see AgentServer}) and the three
 * PSR-15 protocol handlers, each built by a thin factory delegating
 * to {@see AgentServer::resolve()}. Registering `AgentServer` makes
 * the container share one assembly across handler factories; hosts
 * that prefer explicit composition may override the `AgentServer`
 * service with an instance built via {@see AgentServer::create()}.
 *
 * This provider deliberately supplies no implementation and no
 * identity values: the host must register a
 * `A2aForge\Core\TaskStoreInterface`, an
 * `A2aForge\Core\AgentExecutorInterface`, and (for the discovery
 * handler) an `A2aForge\Core\AgentCardProviderInterface`, and must
 * provide the `config` service with an `a2a-forge` section carrying
 * at least `agent_id` and `base_url` (validated by
 * {@see ServerConfig}). Optional services: a
 * `A2aForge\Core\TaskLifecycleListener` and PSR-17 factories
 * (Diactoros fallback applies when absent).
 *
 * The {@see Factory\TaskWorkerFactory} is intentionally not
 * registered here: hosting the worker loop is a host-process concern.
 *
 * Pure and cacheable: no closures, no environment reads.
 */
final class ConfigProvider
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'dependencies' => [
                'invokables' => [
                    SynchronousStreamingDriver::class
                ],
                'aliases' => [
                    StreamingTaskDriverInterface::class => SynchronousStreamingDriver::class,
                ],
                'factories' => [
                    AgentServer::class       => AgentServerFactory::class,
                    AgentCardHandler::class  => AgentCardHandlerFactory::class,
                    JsonRpcHandler::class    => JsonRpcHandlerFactory::class,
                    RestHandler::class       => RestHandlerFactory::class,
                    AgentCardProviderInterface::class => ConfigurableAgentCardProviderFactory::class,
                ],
            ],
        ];
    }
}
