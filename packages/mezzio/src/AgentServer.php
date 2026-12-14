<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Mezzio\Handler\AgentCardHandler;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskLifecycleListener;
use A2aForge\Core\TaskStoreInterface;
use Closure;
use Laminas\Diactoros\ResponseFactory as DiactorosResponseFactory;
use Laminas\Diactoros\StreamFactory as DiactorosStreamFactory;
use Mezzio\Application;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use UnexpectedValueException;

use function sprintf;

/**
 * The A2A server composition root for Mezzio hosts.
 *
 * Assembles the per-agent runtime from a validated {@see ServerConfig}
 * plus explicit collaborators: the native
 * {@see TaskExecutionService} (single lifecycle/persistence owner;
 * ownership is the configured agent id), the three PSR-15 protocol
 * handlers, and the shared value factories.
 *
 * Two entry points:
 *
 * - {@see create()} — explicit assembly from collaborator instances.
 *   This is the primary, host-independent path.
 * - {@see fromContainer()} — PSR-11 assembly: the store and executor
 *   are resolved eagerly (a worker needs nothing else), while the card
 *   provider and PSR-17 factories resolve lazily on first handler
 *   request, so assembling the execution service for a worker never
 *   requires handler-only wiring. PSR-17 factories fall back to
 *   Diactoros (a declared runtime dependency of this package) when the
 *   container does not provide them.
 *
 * {@see resolve()} is the factory entry point: it returns a host-
 * registered `AgentServer` service when one exists (register via
 * {@see create()} in host composition, or via this package's
 * `ConfigProvider`), otherwise it assembles one via
 * {@see fromContainer()}. Handlers are built fresh on each call and
 * share the execution service, store, and value factories.
 */
final class AgentServer
{
    private ?AgentCardProviderInterface $cardProvider = null;

    private ?ResponseFactoryInterface $responses = null;

    private ?StreamFactoryInterface $streams = null;

    /**
     * @param Closure(): AgentCardProviderInterface $cardProviderResolver
     * @param Closure(): ResponseFactoryInterface   $responsesResolver
     * @param Closure(): StreamFactoryInterface     $streamsResolver
     */
    private function __construct(
        private readonly ServerConfig $config,
        private readonly TaskExecutionService $service,
        private readonly TaskStoreInterface $tasks,
        private readonly A2aObjectFactory $objects,
        private readonly VersionNegotiator $versions,
        private readonly ErrorResponseFactory $errors,
        private readonly Closure $cardProviderResolver,
        private readonly Closure $responsesResolver,
        private readonly Closure $streamsResolver,
        private readonly ?StreamingTaskDriverInterface $streamingDriver = null,
    ) {
    }

    /**
     * Assembles the runtime from explicit collaborators. The execution
     * service is owned by `$config->agentId`: records for any other
     * agent must go through that agent's own server/service.
     */
    public static function create(
        ServerConfig $config,
        AgentExecutorInterface $executor,
        AgentCardProviderInterface $cardProvider,
        TaskStoreInterface $tasks,
        ResponseFactoryInterface $responses,
        StreamFactoryInterface $streams,
        ?TaskLifecycleListener $listener = null,
        ?StreamingTaskDriverInterface $streamingDriver = null,
    ): self {
        return new self(
            $config,
            new TaskExecutionService($executor, $tasks, $listener, $config->agentId),
            $tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            static fn (): AgentCardProviderInterface => $cardProvider,
            static fn (): ResponseFactoryInterface => $responses,
            static fn (): StreamFactoryInterface => $streams,
            $streamingDriver,
        );
    }

    /**
     * Assembles the runtime from a PSR-11 container.
     *
     * Required services: `config` (with an `a2a-forge` section),
     * {@see TaskStoreInterface}, {@see AgentExecutorInterface}, and —
     * lazily, on first card-handler request —
     * {@see AgentCardProviderInterface}. Optional: a
     * {@see TaskLifecycleListener} service and PSR-17 factories
     * ({@see ResponseFactoryInterface} / {@see StreamFactoryInterface},
     * Diactoros fallback when absent).
     *
     * `$agentIdOverride` exists for worker processes, which may select
     * a different agent id for that process only.
     *
     * @throws InvalidServerConfigException When the configuration is invalid.
     * @throws UnexpectedValueException     When a required service is absent or mistyped.
     */
    public static function fromContainer(ContainerInterface $container, ?string $agentIdOverride = null): self
    {
        $config = ServerConfig::fromContainer($container);

        if ($agentIdOverride !== null) {
            $config = $config->withAgentId($agentIdOverride);
        }

        $tasks    = self::resolveTasks($container);
        $executor = self::resolveExecutor($container);
        $listener = self::resolveListener($container);

        // Lazy handler collaborators: a worker assembling only the
        // execution service must not trigger card/PSR-17 resolution.
        return new self(
            $config,
            new TaskExecutionService($executor, $tasks, $listener, $config->agentId),
            $tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            static fn (): AgentCardProviderInterface => self::resolveCardProvider($container),
            static fn (): ResponseFactoryInterface => self::resolveResponses($container),
            static fn (): StreamFactoryInterface => self::resolveStreams($container),
            self::resolveStreamingDriver($container),
        );
    }

    /**
     * The factory entry point: a host-registered `AgentServer` service
     * when the container provides one, otherwise a fresh
     * {@see fromContainer()} assembly.
     *
     * @throws UnexpectedValueException When the registered service is mistyped.
     */
    public static function resolve(ContainerInterface $container): self
    {
        if ($container->has(self::class)) {
            $server = $container->get(self::class);

            if ($server instanceof self) {
                return $server;
            }

            throw new UnexpectedValueException(sprintf(
                'Service must be an %s.',
                self::class,
            ));
        }

        return self::fromContainer($container);
    }

    public function config(): ServerConfig
    {
        return $this->config;
    }

    public function executionService(): TaskExecutionService
    {
        return $this->service;
    }

    public function tasks(): TaskStoreInterface
    {
        return $this->tasks;
    }

    public function jsonRpcHandler(): JsonRpcHandler
    {
        return new JsonRpcHandler(
            $this->service,
            $this->tasks,
            $this->objects,
            $this->versions,
            $this->errors,
            $this->responses(),
            $this->streams(),
            new StreamFrameTranslator(),
            null,
            $this->streamingDriver,
            $this->config->streamPollIntervalMs,
            $this->config->streamPageSize,
            $this->config->streamMaxLifetimeSeconds,
        );
    }

    public function restHandler(): RestHandler
    {
        return new RestHandler(
            $this->service,
            $this->tasks,
            $this->objects,
            $this->versions,
            $this->errors,
            $this->responses(),
            $this->streams(),
            $this->config->basePath,
            new StreamFrameTranslator(),
            null,
            $this->streamingDriver,
            $this->config->streamPollIntervalMs,
            $this->config->streamPageSize,
            $this->config->streamMaxLifetimeSeconds,
        );
    }

    public function agentCardHandler(): AgentCardHandler
    {
        return new AgentCardHandler(
            $this->cardProvider(),
            $this->versions,
            $this->errors,
            $this->responses(),
            $this->streams(),
            $this->config->agentId,
        );
    }

    /**
     * Registers the A2A routes for this server's configured mount and
     * discovery paths.
     */
    public function registerRoutes(
        Application $app,
        string $namePrefix = A2aRouteRegistrar::DEFAULT_NAME_PREFIX,
    ): void {
        (new A2aRouteRegistrar())->register(
            $app,
            $this->config->basePath,
            $namePrefix,
            $this->config->discoveryPath,
        );
    }

    private function cardProvider(): AgentCardProviderInterface
    {
        return $this->cardProvider ??= ($this->cardProviderResolver)();
    }

    private function responses(): ResponseFactoryInterface
    {
        return $this->responses ??= ($this->responsesResolver)();
    }

    private function streams(): StreamFactoryInterface
    {
        return $this->streams ??= ($this->streamsResolver)();
    }

    private static function resolveTasks(ContainerInterface $container): TaskStoreInterface
    {
        $store = $container->get(TaskStoreInterface::class);

        if (! $store instanceof TaskStoreInterface) {
            throw new UnexpectedValueException(
                'Service must be a ' . TaskStoreInterface::class . '.',
            );
        }

        return $store;
    }

    private static function resolveExecutor(ContainerInterface $container): AgentExecutorInterface
    {
        if (! $container->has(AgentExecutorInterface::class)) {
            throw new UnexpectedValueException(
                'Service must be an ' . AgentExecutorInterface::class
                . ' registered by host composition (no default executor exists).',
            );
        }

        $executor = $container->get(AgentExecutorInterface::class);

        if (! $executor instanceof AgentExecutorInterface) {
            throw new UnexpectedValueException(
                'Service must be an ' . AgentExecutorInterface::class
                . ' registered by host composition (no default executor exists).',
            );
        }

        return $executor;
    }

    private static function resolveCardProvider(ContainerInterface $container): AgentCardProviderInterface
    {
        if (! $container->has(AgentCardProviderInterface::class)) {
            throw new UnexpectedValueException(
                'Service must be an ' . AgentCardProviderInterface::class . '.',
            );
        }

        $provider = $container->get(AgentCardProviderInterface::class);

        if (! $provider instanceof AgentCardProviderInterface) {
            throw new UnexpectedValueException(
                'Service must be an ' . AgentCardProviderInterface::class . '.',
            );
        }

        return $provider;
    }

    private static function resolveListener(ContainerInterface $container): ?TaskLifecycleListener
    {
        if (! $container->has(TaskLifecycleListener::class)) {
            return null;
        }

        $listener = $container->get(TaskLifecycleListener::class);

        if (! $listener instanceof TaskLifecycleListener) {
            throw new UnexpectedValueException(
                'Service must be a ' . TaskLifecycleListener::class . '.',
            );
        }

        return $listener;
    }

    private static function resolveStreamingDriver(ContainerInterface $container): ?StreamingTaskDriverInterface
    {
        if (! $container->has(StreamingTaskDriverInterface::class)) {
            return null;
        }

        $driver = $container->get(StreamingTaskDriverInterface::class);

        if (! $driver instanceof StreamingTaskDriverInterface) {
            throw new UnexpectedValueException(
                'Service must be a ' . StreamingTaskDriverInterface::class . '.',
            );
        }

        return $driver;
    }

    private static function resolveResponses(ContainerInterface $container): ResponseFactoryInterface
    {
        if ($container->has(ResponseFactoryInterface::class)) {
            /** @var mixed $factory */
            $factory = $container->get(ResponseFactoryInterface::class);

            if ($factory instanceof ResponseFactoryInterface) {
                return $factory;
            }
        }

        return new DiactorosResponseFactory();
    }

    private static function resolveStreams(ContainerInterface $container): StreamFactoryInterface
    {
        if ($container->has(StreamFactoryInterface::class)) {
            /** @var mixed $factory */
            $factory = $container->get(StreamFactoryInterface::class);

            if ($factory instanceof StreamFactoryInterface) {
                return $factory;
            }
        }

        return new DiactorosStreamFactory();
    }
}
