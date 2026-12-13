<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Factory;

use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use Psr\Container\ContainerInterface;

/**
 * Thin PSR-11 factory: all assembly lives in the composition root
 * ({@see AgentServer}).
 */
final class JsonRpcHandlerFactory
{
    public function __invoke(ContainerInterface $container): JsonRpcHandler
    {
        return AgentServer::resolve($container)->jsonRpcHandler();
    }
}
