<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests;

use A2aForge\Core\AgentCardData;
use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\AgentMismatchException;
use A2aForge\Core\Message;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\StaticAgentCardProvider;
use A2aForge\Core\TaskStoreInterface;
use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\Handler\AgentCardHandler;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Mezzio\InvalidServerConfigException;
use A2aForge\Mezzio\ServerConfig;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use A2aForge\Mezzio\Tests\Support\TestContainer;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use Laminas\HttpHandlerRunner\RequestHandlerRunnerInterface;
use Laminas\Stratigility\MiddlewarePipe;
use Mezzio\Application;
use Mezzio\MiddlewareContainer;
use Mezzio\MiddlewareFactory;
use Mezzio\Router\LaminasRouter;
use Mezzio\Router\RouteCollector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionProperty;
use UnexpectedValueException;

/**
 * The composition root assembles the runtime from typed configuration;
 * per-agent ownership survives wiring, and there is no default agent
 * or executor binding.
 */
final class AgentServerTest extends TestCase
{
    /**
     * @param array<string, mixed> $sectionOverrides
     */
    private function container(array $sectionOverrides = []): TestContainer
    {
        $executor = ScriptedExecutor::ok();
        $card     = new StaticAgentCardProvider(
            new AgentCardData('Test Agent', 'A scripted test agent.'),
            'test-agent',
        );

        $section = $sectionOverrides + [
            'agent_id'              => 'test-agent',
            'base_url'              => 'https://forge.test',
            'execution_timeout_seconds' => 300,
            'worker'                => ['id' => 'worker-1'],
        ];

        return new TestContainer(
            ['a2a-forge' => $section],
            [
                TaskStoreInterface::class       => new InMemoryTaskStore(),
                AgentExecutorInterface::class   => $executor,
                AgentCardProviderInterface::class => $card,
            ],
        );
    }

    private function config(): ServerConfig
    {
        return ServerConfig::fromArray([
            'agent_id'  => 'test-agent',
            'base_url'  => 'https://forge.test',
        ]);
    }

    #[Test]
    public function createBuildsHandlersAndRunsTheConfiguredAgent(): void
    {
        $server = AgentServer::create(
            $this->config(),
            ScriptedExecutor::ok(),
            new StaticAgentCardProvider(new AgentCardData('Test Agent', 'A scripted test agent.')),
            new InMemoryTaskStore(),
            new ResponseFactory(),
            new StreamFactory(),
        );

        self::assertSame('test-agent', $server->config()->agentId);
        self::assertInstanceOf(JsonRpcHandler::class, $server->jsonRpcHandler());
        self::assertInstanceOf(RestHandler::class, $server->restHandler());
        self::assertInstanceOf(AgentCardHandler::class, $server->agentCardHandler());

        $result = $server->executionService()->run(new ExecutionRequest(
            Message::text('hi', 'ctx-1', 'm-1'),
            taskId: 'task-1',
        ));

        self::assertSame('answer: hi', $result->text());
    }

    #[Test]
    public function fromContainerBuildsHandlersAndRunsTheConfiguredAgent(): void
    {
        $server = AgentServer::fromContainer($this->container());

        self::assertSame('test-agent', $server->config()->agentId);
        self::assertInstanceOf(JsonRpcHandler::class, $server->jsonRpcHandler());
        self::assertInstanceOf(RestHandler::class, $server->restHandler());
        self::assertInstanceOf(AgentCardHandler::class, $server->agentCardHandler());

        $result = $server->executionService()->run(new ExecutionRequest(
            Message::text('hi', 'ctx-1', 'm-1'),
            taskId: 'task-1',
        ));

        self::assertSame('answer: hi', $result->text());
    }

    #[Test]
    public function handlersShareTheSingleExecutionService(): void
    {
        $server  = AgentServer::fromContainer($this->container());
        $handler = $server->jsonRpcHandler();

        $property = new ReflectionProperty($handler, 'service');

        // Same instance, not a second service over the same store: one
        // persistence owner, no circular or duplicate construction.
        self::assertSame($server->executionService(), $property->getValue($handler));
    }

    #[Test]
    public function agentIdOverrideRebindsAgentOwnership(): void
    {
        $container = $this->container();
        $server    = AgentServer::fromContainer($container, 'other-agent');
        $store     = $container->get(TaskStoreInterface::class);
        assert($store instanceof TaskStoreInterface);

        self::assertSame('other-agent', $server->config()->agentId);

        // A record owned by another agent must be rejected, not executed.
        $store->create('foreign-1', 'ctx-1', 'test-agent', 'hi', 'm-foreign');

        $this->expectException(AgentMismatchException::class);

        $server->executionService()->executeRecord($store->get('foreign-1'));
    }

    #[Test]
    public function missingAgentIdIsLoudInsteadOfDefaulting(): void
    {
        $container = $this->container();
        $config    = $container->get('config');
        unset($config['a2a-forge']['agent_id']);

        try {
            AgentServer::fromContainer(new TestContainer($config, [
                TaskStoreInterface::class     => new InMemoryTaskStore(),
                AgentExecutorInterface::class => ScriptedExecutor::ok(),
            ]));
            self::fail('Expected InvalidServerConfigException.');
        } catch (InvalidServerConfigException $e) {
            self::assertSame(
                'a2a-forge.agent_id',
                $e->problems[0]->field,
            );
            self::assertSame('missing_field', $e->problems[0]->code);
        }
    }

    #[Test]
    public function missingExecutorIsLoudInsteadOfDefaulting(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('AgentExecutorInterface');

        AgentServer::fromContainer(new TestContainer(
            ['a2a-forge' => ['agent_id' => 'test-agent', 'base_url' => 'https://forge.test']],
            [TaskStoreInterface::class => new InMemoryTaskStore()],
        ));
    }

    #[Test]
    public function resolveReturnsARegisteredServerInstance(): void
    {
        $server = AgentServer::fromContainer($this->container());
        $container = new TestContainer([], [AgentServer::class => $server]);

        self::assertSame($server, AgentServer::resolve($container));
    }

    #[Test]
    public function resolveRejectsAMistypedRegistration(): void
    {
        $this->expectException(UnexpectedValueException::class);

        AgentServer::resolve(new TestContainer([], [AgentServer::class => new \stdClass()]));
    }

    #[Test]
    public function registerRoutesUsesTheConfiguredMountAndDiscoveryPaths(): void
    {
        $config = ServerConfig::fromArray([
            'agent_id'        => 'test-agent',
            'base_url'        => 'https://forge.test',
            'base_path'       => '/custom',
            'discovery_path'  => '/.well-known/custom-card.json',
        ]);

        $server = AgentServer::create(
            $config,
            ScriptedExecutor::ok(),
            new StaticAgentCardProvider(new AgentCardData('Test Agent', 'A scripted test agent.')),
            new InMemoryTaskStore(),
            new ResponseFactory(),
            new StreamFactory(),
        );

        $app = $this->application();
        $server->registerRoutes($app, 'custom.a2a');

        $routes = $app->getRoutes();
        self::assertCount(14, $routes);

        $paths = [];
        foreach ($routes as $route) {
            $paths[$route->getName()] = $route->getPath();
        }

        self::assertSame('/.well-known/custom-card.json', $paths['custom.a2a.card']);
        self::assertSame('/custom', $paths['custom.a2a.rpc']);
        self::assertSame('/custom/', $paths['custom.a2a.rpc.trailing-slash']);
        self::assertSame('/custom/message:send', $paths['custom.a2a.message.send']);
    }

    private function application(): Application
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        $container = new TestContainer([], [
            AgentCardHandler::class => $handler,
            JsonRpcHandler::class   => $handler,
            RestHandler::class      => $handler,
        ]);

        return new Application(
            new MiddlewareFactory(new MiddlewareContainer($container)),
            new MiddlewarePipe(),
            new RouteCollector(new LaminasRouter()),
            $this->createStub(RequestHandlerRunnerInterface::class),
        );
    }
}
