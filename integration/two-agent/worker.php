<?php

declare(strict_types=1);

/**
 * Worker process for one harness agent: claims submitted tasks from the
 * agent's own SQLite store and executes them via CORE's TaskWorker loop.
 * Runs until terminated by the test harness (SIGTERM/SIGKILL).
 */

use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskWorker;
use A2aForge\Harness\AgentFactory;

require __DIR__ . '/vendor/autoload.php';

$agent  = AgentFactory::env('A2A_HARNESS_AGENT');
$store  = AgentFactory::store();

$service = new TaskExecutionService(
    AgentFactory::executor($agent),
    $store,
    null,
    $agent,
);

$worker = new TaskWorker(
    $store,
    $service,
    'harness-' . $agent . '-worker',
    leaseSeconds: 10,
    idleSleepMs: 100,
    verbose: true,
    resumable: false,
    log: static function (string $message): void {
        fwrite(STDERR, '[worker] ' . $message . PHP_EOL);
    },
);

$worker->run();
