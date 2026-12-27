<?php

declare(strict_types=1);

use A2aForge\Mezzio\Factory\TaskWorkerFactory;
use Psr\Container\ContainerInterface;

require __DIR__ . '/vendor/autoload.php';

/** @var ContainerInterface $container */
$container = require __DIR__ . '/config/container.php';
$worker = (new TaskWorkerFactory())($container);

fwrite(STDOUT, "A2A Forge Mezzio demo worker started.\n");
fwrite(STDOUT, "Agent: demo-agent\n");
fwrite(STDOUT, "Waiting for tasks...\n");

$worker->run();
