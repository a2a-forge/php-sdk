<?php

/**
 * Worker process for multi-worker integration test.
 *
 * Each invocation is a separate OS process with its own PDO connection.
 * Loops claiming tasks assigned to WORKER_ID, simulates work, and saves
 * results. Outputs JSON on stdout with claimed and processed task IDs.
 *
 * Environment:
 *   WORKER_ID        - this worker's id
 *   A2A_PG_HOST/PORT/DBNAME/USER/PASSWORD - PostgreSQL connection
 */

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Storage\PostgreSql\PostgreSqlTaskStore;

$workerId = getenv('WORKER_ID') ?: 'worker-unknown';

$dsn = [
    'host'     => getenv('A2A_PG_HOST') ?: 'localhost',
    'port'     => getenv('A2A_PG_PORT') ?: '5433',
    'dbname'   => getenv('A2A_PG_DBNAME') ?: 'a2a_forge_test',
    'user'     => getenv('A2A_PG_USER') ?: 'postgres',
    'password' => getenv('A2A_PG_PASSWORD') ?: 'postgres',
];

$store = new PostgreSqlTaskStore($dsn, 60);

$claimed   = [];
$processed = [];
$error     = null;
$debug     = [];

try {
    $debug[] = "Worker {$workerId} started, store created";
    $debug[] = "DSN host={$dsn['host']} port={$dsn['port']} dbname={$dsn['dbname']}";

    // Each worker loops claiming tasks until none remain.
    $emptyRuns = 0;

    while ($emptyRuns < 10) {
        $task = $store->claimNext($workerId, 60);

        if ($task === null) {
            $emptyRuns++;
            usleep(50_000);
            continue;
        }

        $emptyRuns = 0;
        $taskId    = $task->taskId;
        $claimed[] = $taskId;
        $debug[]   = "Claimed {$taskId}";

        // Simulate work: progress events + final completion.
        usleep(mt_rand(50_000, 200_000));

        $store->saveResult(
            new ExecutionResult(
                taskId: $taskId,
                contextId: $task->contextId,
                state: TaskState::Completed,
                messages: [
                    new Message(
                        Message::newId(),
                        Role::Agent,
                        [['text' => "Processed by {$workerId}"]],
                        $task->contextId,
                    ),
                ],
            ),
            $workerId,
        );

        $processed[] = $taskId;
        $debug[]     = "Processed {$taskId}";
        fwrite(STDERR, "{$workerId}: completed {$taskId}\n");
    }

    $debug[] = "Worker {$workerId} done: claimed=" . count($claimed) . " processed=" . count($processed);
} catch (Throwable $e) {
    $error   = $e->getMessage();
    $debug[] = "ERROR: {$error}";
    fwrite(STDERR, "{$workerId}: ERROR: {$error}\n");
}

error_log(implode(" | ", $debug));

echo json_encode([
    'worker'    => $workerId,
    'claimed'   => $claimed,
    'processed' => $processed,
    'error'     => $error,
]);
