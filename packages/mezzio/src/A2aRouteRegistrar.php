<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\A2aProtocol;
use A2aForge\Mezzio\Handler\AgentCardHandler;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use InvalidArgumentException;
use LogicException;
use Mezzio\Application;

use function array_column;
use function array_intersect;
use function array_values;
use function implode;
use function preg_replace;
use function rtrim;
use function sprintf;
use function str_starts_with;
use function strtoupper;
use function trim;

/**
 * Mezzio route registration for the A2A server surfaces.
 *
 * This is the Mezzio integration boundary for routes: the host application
 * calls {@see register()} once from its routes definition and the A2A
 * routes plus the four push-notification stubs are registered explicitly
 * and predictably — no scanning, no
 * duplicate registration (guarded). The base path is configurable so a host
 * can mount the protocol endpoints under a prefix; the discovery path is
 * independently configurable (default: the well-known agent-card URI) and
 * is intentionally never prefixed by the base path.
 *
 * Placeholder syntax follows FastRoute's Std route parser:
 * `{name}` placeholders, not `:name` (a `:name` placeholder is treated
 * as literal text and will not match parameterized segments). The handlers read
 * the task id from the request path themselves; placeholder values are
 * not used for routing decisions.
 *
 * Handlers are referenced by class name only — services are never
 * constructed here; the container factories
 * (`JsonRpcHandlerFactory` etc., delegating to `AgentServer`) build them
 * lazily through the Mezzio middleware factory.
 */
final class A2aRouteRegistrar
{
    public const DEFAULT_NAME_PREFIX = 'a2aforge.a2a';

    /**
     * The route table as pure data (no Application required), so hosts and
     * tests can inspect exactly what {@see register()} will add.
     *
     * @return list<array{methods: list<string>, path: string, handler: class-string, name: string}>
     * @throws InvalidArgumentException When $basePath or $discoveryPath is not an absolute path.
     */
    public static function definitions(
        string $basePath = A2aProtocol::BASE_PATH,
        string $namePrefix = self::DEFAULT_NAME_PREFIX,
        string $discoveryPath = A2aProtocol::AGENT_CARD_PATH,
    ): array {
        $base      = self::normalizeBasePath($basePath);
        $discovery = self::normalizeDiscoveryPath($discoveryPath);

        return [
            [
                'methods' => ['GET'],
                'path'    => $discovery,
                'handler' => AgentCardHandler::class,
                'name'    => $namePrefix . '.card',
            ],
            [
                'methods' => ['POST'],
                'path'    => $base === '' ? '/' : $base,
                'handler' => JsonRpcHandler::class,
                'name'    => $namePrefix . '.rpc',
            ],
            // Accept trailing-slash variant of the JSON-RPC endpoint so
            // clients that append "/" to the base URL still reach the handler.
            [
                'methods' => ['POST'],
                'path'    => $base . '/',
                'handler' => JsonRpcHandler::class,
                'name'    => $namePrefix . '.rpc.trailing-slash',
            ],
            [
                'methods' => ['POST'],
                'path'    => $base . A2aProtocol::PATH_MESSAGE_SEND,
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.message.send',
            ],
            [
                'methods' => ['POST'],
                'path'    => $base . A2aProtocol::PATH_MESSAGE_STREAM,
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.message.stream',
            ],
            [
                'methods' => ['GET'],
                'path'    => $base . A2aProtocol::PATH_TASKS,
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.tasks.list',
            ],
            // SubscribeToTask over HTTP+JSON is POST /tasks/{id}:subscribe
            // (spec 3.1.6). GET is not a defined binding for this operation;
            // only POST is registered, so a GET is rejected with 405.
            [
                'methods' => ['POST'],
                'path'    => $base . A2aProtocol::PATH_TASKS . '/{id}:subscribe',
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.task.subscribe',
            ],
            [
                'methods' => ['GET'],
                'path'    => $base . A2aProtocol::PATH_TASKS . '/{id}',
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.task',
            ],
            [
                'methods' => ['POST'],
                'path'    => $base . A2aProtocol::PATH_TASKS . '/{id}:cancel',
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.task.cancel',
            ],
            [
                'methods' => ['GET'],
                'path'    => $base . A2aProtocol::PATH_EXTENDED_AGENT_CARD,
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.extended_card',
            ],
            // Push-notification configuration operations (spec 3.4). This agent
            // advertises pushNotifications=false, so all four routes are
            // registered and rejected with PushNotificationNotSupportedError
            // (-32003 / HTTP 400) by RestHandler::route() instead of 404.
            [
                'methods' => ['POST'],
                'path'    => $base . A2aProtocol::PATH_TASKS . '/{id}/pushNotificationConfigs',
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.task.pushNotificationConfig.create',
            ],
            [
                'methods' => ['GET'],
                'path'    => $base . A2aProtocol::PATH_TASKS . '/{id}/pushNotificationConfigs',
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.task.pushNotificationConfig.list',
            ],
            [
                'methods' => ['GET'],
                'path'    => $base . A2aProtocol::PATH_TASKS . '/{id}/pushNotificationConfigs/{configId}',
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.task.pushNotificationConfig.get',
            ],
            [
                'methods' => ['DELETE'],
                'path'    => $base . A2aProtocol::PATH_TASKS . '/{id}/pushNotificationConfigs/{configId}',
                'handler' => RestHandler::class,
                'name'    => $namePrefix . '.task.pushNotificationConfig.delete',
            ],
        ];
    }

    /**
     * Registers the A2A routes and the four push-notification stubs on the
     * application exactly once.
     *
     * @throws InvalidArgumentException When $basePath or $discoveryPath is not an absolute path.
     * @throws LogicException           When any route name is already registered.
     */
    public function register(
        Application $app,
        string $basePath = A2aProtocol::BASE_PATH,
        string $namePrefix = self::DEFAULT_NAME_PREFIX,
        string $discoveryPath = A2aProtocol::AGENT_CARD_PATH,
    ): void {
        $definitions = self::definitions($basePath, $namePrefix, $discoveryPath);
        $names       = array_column($definitions, 'name');
        $existing    = [];
        $takenPaths  = [];

        foreach ($app->getRoutes() as $route) {
            $existing[] = $route->getName();

            $methods = $route->getAllowedMethods();

            foreach ($methods ?? ['*'] as $method) {
                $takenPaths[strtoupper((string) $method) . ' ' . $route->getPath()] = true;
            }
        }

        $duplicates = array_values(array_intersect($names, $existing));

        if ($duplicates !== []) {
            throw new LogicException(sprintf(
                'A2A routes already registered, refusing duplicate registration: %s.',
                implode(', ', $duplicates),
            ));
        }

        // Pre-validate every path/method pair before registering any of
        // them (E5/F-E4-4): a collision must fail atomically instead of
        // leaving a partially registered route table behind.
        $seen = [];

        foreach ($definitions as $definition) {
            foreach ($definition['methods'] as $method) {
                $key = strtoupper($method) . ' ' . $definition['path'];

                if (isset($takenPaths[$key]) || isset($seen[$key]) || isset($takenPaths['* ' . $definition['path']])) {
                    throw new LogicException(sprintf(
                        'A2A route %s %s collides with an existing route, refusing registration.',
                        $method,
                        $definition['path'],
                    ));
                }

                $seen[$key] = true;
            }
        }

        foreach ($definitions as $definition) {
            $app->route($definition['path'], $definition['handler'], $definition['methods'], $definition['name']);
        }
    }

    private static function normalizeDiscoveryPath(string $discoveryPath): string
    {
        $normalized = self::normalizeBasePath($discoveryPath);

        if ($normalized === '') {
            throw new InvalidArgumentException(sprintf(
                'A2A discovery path "%s" must name a concrete path, not the root.',
                $discoveryPath,
            ));
        }

        return $normalized;
    }

    private static function normalizeBasePath(string $basePath): string
    {
        $basePath = trim($basePath);

        // Collapse duplicate separators: `//a2a` mounts at `/a2a`, never
        // at a literal double-slash route path.
        $basePath = (string) preg_replace('#/+#', '/', $basePath);

        if ($basePath === '/') {
            return '';
        }

        if (! str_starts_with($basePath, '/')) {
            throw new InvalidArgumentException(sprintf(
                'A2A route base path "%s" must be an absolute path starting with "/".',
                $basePath,
            ));
        }

        return rtrim($basePath, '/');
    }
}
