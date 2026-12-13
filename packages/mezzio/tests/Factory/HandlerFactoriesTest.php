<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Factory;

use A2aForge\Core\AgentCardData;
use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\StaticAgentCardProvider;
use A2aForge\Core\TaskStoreInterface;
use A2aForge\Core\TaskWorker;
use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\ConfigProvider;
use A2aForge\Mezzio\Factory\AgentCardHandlerFactory;
use A2aForge\Mezzio\Factory\AgentServerFactory;
use A2aForge\Mezzio\Factory\JsonRpcHandlerFactory;
use A2aForge\Mezzio\Factory\RestHandlerFactory;
use A2aForge\Mezzio\Handler\AgentCardHandler;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use A2aForge\Mezzio\Tests\Support\TestContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class HandlerFactoriesTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return ['a2a-forge' => [
            'agent_id' => 'test-agent',
            'base_url' => 'https://forge.test',
        ]];
    }

    private function container(): TestContainer
    {
        return new TestContainer($this->config(), [
            TaskStoreInterface::class         => new InMemoryTaskStore(),
            AgentExecutorInterface::class     => ScriptedExecutor::ok(),
            AgentCardProviderInterface::class => new StaticAgentCardProvider(
                new AgentCardData('Test Agent', 'A scripted test agent.'),
                'test-agent',
            ),
        ]);
    }

    #[Test]
    public function handlerFactoriesBuildHandlersFromContainerServices(): void
    {
        $container = $this->container();

        self::assertInstanceOf(JsonRpcHandler::class, (new JsonRpcHandlerFactory())($container));
        self::assertInstanceOf(RestHandler::class, (new RestHandlerFactory())($container));
        self::assertInstanceOf(AgentCardHandler::class, (new AgentCardHandlerFactory())($container));
    }

    #[Test]
    public function handlerFactoriesDelegateToARegisteredAgentServer(): void
    {
        $server = AgentServer::fromContainer($this->container());
        $container = new TestContainer([], [AgentServer::class => $server]);

        $handler = (new JsonRpcHandlerFactory())($container);

        $property = new ReflectionProperty($handler, 'service');
        self::assertSame($server->executionService(), $property->getValue($handler));
    }

    #[Test]
    public function agentServerFactoryAssemblesFromContainer(): void
    {
        $server = (new AgentServerFactory())($this->container());

        self::assertInstanceOf(AgentServer::class, $server);
        self::assertSame('test-agent', $server->config()->agentId);
    }

    #[Test]
    public function configProviderRegistersTheServerAndHandlersOnly(): void
    {
        $config    = (new ConfigProvider())();
        $factories = $config['dependencies']['factories'] ?? [];

        self::assertSame(AgentServerFactory::class, $factories[AgentServer::class] ?? null);
        self::assertSame(AgentCardHandlerFactory::class, $factories[AgentCardHandler::class] ?? null);
        self::assertSame(JsonRpcHandlerFactory::class, $factories[JsonRpcHandler::class] ?? null);
        self::assertSame(RestHandlerFactory::class, $factories[RestHandler::class] ?? null);

        // The worker loop is host-process composition, not container wiring.
        self::assertArrayNotHasKey(TaskWorker::class, $factories);
    }
}
