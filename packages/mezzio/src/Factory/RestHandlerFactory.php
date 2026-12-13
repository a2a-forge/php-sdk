<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Factory;

use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\Handler\RestHandler;
use Psr\Container\ContainerInterface;

/**
 * Thin PSR-11 factory: all assembly lives in the composition root
 * ({@see AgentServer}).
 */
final class RestHandlerFactory
{
    public function __invoke(ContainerInterface $container): RestHandler
    {
        return AgentServer::resolve($container)->restHandler();
    }
}
