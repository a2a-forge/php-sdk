<?php

declare(strict_types=1);

namespace App\Factory;

use A2aForge\Core\AgentExecutorInterface;
use App\Agent\DemoAgentExecutor;
use Psr\Container\ContainerInterface;

/**
 * Creates the A2A agent executor.
 */
final class AgentExecutorFactory
{
    public function __invoke(ContainerInterface $container): AgentExecutorInterface
    {
        return new DemoAgentExecutor();
    }
}
