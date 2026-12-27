<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests;

use A2aForge\Core\A2aProtocol;
use A2aForge\Mezzio\A2aRouteRegistrar;
use A2aForge\Mezzio\Handler\AgentCardHandler;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Mezzio\Tests\Support\TestContainer;
use InvalidArgumentException;
use Laminas\Diactoros\Response;
use Laminas\HttpHandlerRunner\RequestHandlerRunnerInterface;
use Laminas\Stratigility\MiddlewarePipe;
use LogicException;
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

use function array_column;
use function array_map;
use function array_unique;
use function array_values;

/**
 * The Mezzio integration boundary for routes — the ten A2A routes
 * are explicit data, prefix-configurable, registered exactly once, and
 * handlers are referenced by class name (never constructed here).
 */
final class A2aRouteRegistrarTest extends TestCase
{
    #[Test]
    public function defaultDefinitionsCoverAllRoutesExactlyOnce(): void
    {
        $definitions = A2aRouteRegistrar::definitions();

        self::assertCount(14, $definitions);

        $names = array_column($definitions, 'name');
        self::assertSame($names, array_values(array_unique($names)));

        $expected = [
            ['GET', A2aProtocol::AGENT_CARD_PATH, AgentCardHandler::class, 'a2aforge.a2a.card'],
            ['POST', A2aProtocol::BASE_PATH, JsonRpcHandler::class, 'a2aforge.a2a.rpc'],
            ['POST', A2aProtocol::BASE_PATH . '/', JsonRpcHandler::class, 'a2aforge.a2a.rpc.trailing-slash'],
            ['POST', '/a2a/message:send', RestHandler::class, 'a2aforge.a2a.message.send'],
            ['POST', '/a2a/message:stream', RestHandler::class, 'a2aforge.a2a.message.stream'],
            ['GET', '/a2a/tasks', RestHandler::class, 'a2aforge.a2a.tasks.list'],
            ['POST', '/a2a/tasks/{id}:subscribe', RestHandler::class, 'a2aforge.a2a.task.subscribe'],
            ['GET', '/a2a/tasks/{id}', RestHandler::class, 'a2aforge.a2a.task'],
            ['POST', '/a2a/tasks/{id}:cancel', RestHandler::class, 'a2aforge.a2a.task.cancel'],
            ['GET', '/a2a/extendedAgentCard', RestHandler::class, 'a2aforge.a2a.extended_card'],
            ['POST', '/a2a/tasks/{id}/pushNotificationConfigs', RestHandler::class, 'a2aforge.a2a.task.pushNotificationConfig.create'],
            ['GET', '/a2a/tasks/{id}/pushNotificationConfigs', RestHandler::class, 'a2aforge.a2a.task.pushNotificationConfig.list'],
            ['GET', '/a2a/tasks/{id}/pushNotificationConfigs/{configId}', RestHandler::class, 'a2aforge.a2a.task.pushNotificationConfig.get'],
            ['DELETE', '/a2a/tasks/{id}/pushNotificationConfigs/{configId}', RestHandler::class, 'a2aforge.a2a.task.pushNotificationConfig.delete'],
        ];

        foreach ($expected as $index => [$method, $path, $handler, $name]) {
            self::assertSame([$method], $definitions[$index]['methods'], $name);
            self::assertSame($path, $definitions[$index]['path'], $name);
            self::assertSame($handler, $definitions[$index]['handler'], $name);
            self::assertSame($name, $definitions[$index]['name']);
        }
    }

    #[Test]
    public function customPrefixAppliesToProtocolPathsButNotToTheDiscoveryCard(): void
    {
        $definitions = A2aRouteRegistrar::definitions('/custom', 'custom.a2a');

        self::assertSame(A2aProtocol::AGENT_CARD_PATH, $definitions[0]['path']);
        self::assertSame('/custom', $definitions[1]['path']);
        self::assertSame('/custom/', $definitions[2]['path']);
        self::assertSame('/custom/message:send', $definitions[3]['path']);
        self::assertSame(['POST'], $definitions[6]['methods']);
        self::assertSame('/custom/tasks/{id}:subscribe', $definitions[6]['path']);
        self::assertSame('/custom/tasks/{id}:cancel', $definitions[8]['path']);
        self::assertSame('custom.a2a.card', $definitions[0]['name']);
        self::assertSame('custom.a2a.rpc', $definitions[1]['name']);
    }

    #[Test]
    public function customDiscoveryPathIsIndependentOfTheBasePath(): void
    {
        $definitions = A2aRouteRegistrar::definitions('/custom', 'custom.a2a', '/.well-known/custom-card.json');

        self::assertSame('/.well-known/custom-card.json', $definitions[0]['path']);
        self::assertSame('/custom', $definitions[1]['path']);
    }

    #[Test]
    public function rootDiscoveryPathIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must name a concrete path');

        A2aRouteRegistrar::definitions('/a2a', 'a2aforge.a2a', '/');
    }

    #[Test]
    public function trailingSlashRootAndDoubleSlashBasesAreNormalized(): void
    {
        self::assertSame('/a2a', A2aRouteRegistrar::definitions('/a2a/')[1]['path']);
        self::assertSame('/', A2aRouteRegistrar::definitions('/')[1]['path']);
        self::assertSame('/', A2aRouteRegistrar::definitions('/')[2]['path']);
        self::assertSame('/message:send', A2aRouteRegistrar::definitions('/')[3]['path']);
        // Duplicate separators collapse instead of producing literal
        // double-slash route paths.
        self::assertSame('/a2a', A2aRouteRegistrar::definitions('//a2a')[1]['path']);
        self::assertSame('/a2a/', A2aRouteRegistrar::definitions('//a2a')[2]['path']);
        self::assertSame('/api/v1/a2a', A2aRouteRegistrar::definitions('/api//v1///a2a')[1]['path']);
        self::assertSame('/api/v1/a2a/', A2aRouteRegistrar::definitions('/api//v1///a2a')[2]['path']);
        self::assertSame('/api/v1/a2a/message:send', A2aRouteRegistrar::definitions('/api//v1///a2a')[3]['path']);
    }

    #[Test]
    public function pathCollisionFailsAtomicallyWithoutPartialRegistration(): void
    {
        $app = $this->application();
        // An unrelated host route already owns one A2A path/method pair
        // under a different name.
        $app->post('/a2a/message:send', RestHandler::class, 'host.own.route');

        try {
            (new A2aRouteRegistrar())->register($app);
            self::fail('Expected LogicException for the colliding route.');
        } catch (LogicException $e) {
            self::assertStringContainsString('collides', $e->getMessage());
        }

        // Nothing was registered: only the host's own route exists.
        self::assertCount(1, $app->getRoutes());
    }

    #[Test]
    public function relativeBasePathIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an absolute path');

        A2aRouteRegistrar::definitions('a2a');
    }

    #[Test]
    public function registerAddsAllRoutesToAMezzioApplication(): void
    {
        $app = $this->application();

        (new A2aRouteRegistrar())->register($app);

        $routes = $app->getRoutes();
        self::assertCount(14, $routes);

        $names = array_map(static fn ($route): string => $route->getName(), $routes);
        self::assertContains('a2aforge.a2a.card', $names);
        self::assertContains('a2aforge.a2a.rpc', $names);
        self::assertContains('a2aforge.a2a.rpc.trailing-slash', $names);
        self::assertContains('a2aforge.a2a.task.cancel', $names);
        self::assertContains('a2aforge.a2a.task.subscribe', $names);
        self::assertContains('a2aforge.a2a.task.pushNotificationConfig.create', $names);
        self::assertContains('a2aforge.a2a.task.pushNotificationConfig.delete', $names);
    }

    #[Test]
    public function subscribeIsPostOnlyAndPushStubsAreRoutedWithCorrectMethods(): void
    {
        $definitions = A2aRouteRegistrar::definitions();

        $subscribe = array_values(array_filter(
            $definitions,
            static fn (array $d): bool => str_contains($d['path'], ':subscribe'),
        ));
        self::assertCount(1, $subscribe);
        self::assertSame(['POST'], $subscribe[0]['methods']);

        // Regression: the old stray POST /tasks "subscribe" and the old GET
        // /tasks/:id:subscribe must not exist; /tasks is GET-only and every
        // :subscribe route is POST-only.
        foreach ($definitions as $definition) {
            if ($definition['path'] === '/a2a/tasks') {
                self::assertSame(['GET'], $definition['methods']);
            }
            if (str_contains($definition['path'], ':subscribe')) {
                self::assertSame(['POST'], $definition['methods']);
            }
        }

        $expected = [
            ['POST', '/a2a/tasks/{id}/pushNotificationConfigs'],
            ['GET', '/a2a/tasks/{id}/pushNotificationConfigs'],
            ['GET', '/a2a/tasks/{id}/pushNotificationConfigs/{configId}'],
            ['DELETE', '/a2a/tasks/{id}/pushNotificationConfigs/{configId}'],
        ];
        foreach ($expected as [$method, $path]) {
            $matching = array_values(array_filter(
                $definitions,
                static fn (array $d): bool => $d['path'] === $path && $d['methods'] === [$method],
            ));
            self::assertCount(1, $matching, "missing {$method} {$path}");
        }
    }

    #[Test]
    public function registeringTwiceIsRejectedInsteadOfDuplicatingRoutes(): void
    {
        $app = $this->application();
        $registrar = new A2aRouteRegistrar();
        $registrar->register($app);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already registered');

        $registrar->register($app);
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
