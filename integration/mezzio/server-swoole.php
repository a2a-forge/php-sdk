<?php

declare(strict_types=1);

use Mezzio\Application;
use Mezzio\MiddlewareFactory;
use Mezzio\Swoole\SwooleRequestHandlerRunner;
use Psr\Container\ContainerInterface;

chdir(__DIR__);

require 'vendor/autoload.php';

/**
 * Self-called anonymous function that creates its own scope and keeps the
 * global namespace clean.
 */
(function (): void {
    /** @var ContainerInterface $container */
    $container = require 'config/container.php';

    /** @var Application $app */
    $app = $container->get(Application::class);
    $factory = $container->get(MiddlewareFactory::class);

    // Apply the declarative pipeline and routing configuration, exactly as
    // public/index.php does for the PHP built-in server.
    (require 'config/pipeline.php')($app, $factory, $container);
    (require 'config/routes.php')($app, $factory, $container);

    /** @var SwooleRequestHandlerRunner $runner */
    $runner = $container->get(SwooleRequestHandlerRunner::class);

    $config = $container->get('config');
    $serverConfig = $config['mezzio-swoole']['swoole-http-server'] ?? [];
    $host     = $serverConfig['host'] ?? '127.0.0.1';
    $port     = $serverConfig['port'] ?? 8098;

    fwrite(STDERR, "Swoole server starting on {$host}:{$port}...\n");
    $runner->run();
})();
