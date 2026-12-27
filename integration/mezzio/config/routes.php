<?php

declare(strict_types=1);

use A2aForge\Mezzio\AgentServer;
use Mezzio\Application;
use Mezzio\MiddlewareFactory;
use Psr\Container\ContainerInterface;

return static function (
    Application $app,
    MiddlewareFactory $factory,
    ContainerInterface $container,
): void {
    AgentServer::fromContainer($container)->registerRoutes($app);
};
