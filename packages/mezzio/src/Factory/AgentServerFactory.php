<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Factory;

use A2aForge\Mezzio\AgentServer;
use Psr\Container\ContainerInterface;

/**
 * Thin PSR-11 factory: assembles the composition root from the
 * container ({@see AgentServer::fromContainer()}).
 */
final class AgentServerFactory
{
    public function __invoke(ContainerInterface $container): AgentServer
    {
        return AgentServer::fromContainer($container);
    }
}
