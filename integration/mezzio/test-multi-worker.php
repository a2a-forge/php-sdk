<?php

/**
 * Multi-worker integration test for the PostgreSQL-backed Mezzio example.
 *
 * Spawns real, separate PHP worker processes (each with its own PDO
 * connection to PostgreSQL) and verifies:
 *   - Exactly one worker claims each task (FOR UPDATE claiming)
 *   - Concurrent execution of different tasks by different workers
 *   - Consistent task state and event persistence
 *   - Recovery after worker termination (expired lease reclaimed by another)
 *
 * Requires a running PostgreSQL instance on localhost:5433.
 *
 * Usage:
 *   A2A_STORAGE_BACKEND=postgresql \
 *   A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
 *   A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
 *   php test-multi-worker.php
 */

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use A2aForge\Core\TaskState;
use A2aForge\Storage\PostgreSql\PostgreSqlTaskStore;

$dsn = [
    'host'     => getenv('A2A_PG_HOST') ?: 'localhost',
    'port'     => getenv('A2A_PG_PORT') ?: '5433',
    'dbname'   => getenv('A2A_PG_DBNAME') ?: 'a2a_forge_test',
    'user'     => getenv('A2A_PG_USER') ?: 'postgres',
    'password' => getenv('A2A_PG_PASSWORD') ?: 'postgres',
];

$store = new PostgreSqlTaskStore($dsn);

// Clean schema for a deterministic run.
$pdo = new PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s', $dsn['host'], $dsn['port'], $dsn['dbname']),
    $dsn['user'],
    $dsn['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$pdo->exec('DROP TABLE IF EXISTS a2a_task_events CASCADE');
$pdo->exec('DROP TABLE IF EXISTS a2a_tasks CASCADE');
unset($pdo);

// Re-apply migration on clean schema.
$store = new PostgreSqlTaskStore($dsn);

$pass     = true;
$failures = [];

function check(bool $condition, string $message, array &$failures): void
{
    if ($condition) {
        echo "  PASS: {$message}\n";
    } else {
        echo "  FAIL: {$message}\n";
        $failures[] = $message;
    }
}

// ---------------------------------------------------------------------------
// Phase 1: Seed tasks
// ---------------------------------------------------------------------------
echo "Phase 1: Seeding 6 tasks\n";

$taskIds = [];
for ($i = 1; $i <= 6; $i++) {
    $taskId = "task-mw-{$i}";
    $store->create($taskId, 'ctx-mw', 'demo-agent', "Task {$i} payload", "msg-{$i}");
    $taskIds[] = $taskId;
    echo "  Created {$taskId}\n";
}

foreach ($taskIds as $taskId) {
    check($store->has($taskId), "Task {$taskId} exists after creation", $failures);
}

// ---------------------------------------------------------------------------
// Phase 2: Concurrent claiming from multiple worker processes
// ---------------------------------------------------------------------------
echo "\nPhase 2: Concurrent claiming (4 workers, 6 tasks)\n";

// Each worker runs as a separate PHP process with its own store connection.
// The worker script claims tasks in a loop, processes them (simulated work),
// and writes results back. We launch all workers simultaneously.
$workerCount = 4;
$workerPids  = [];

$workerScript = __DIR__ . '/multi-worker-worker.php';

$env = [
    'A2A_PG_HOST'     => $dsn['host'],
    'A2A_PG_PORT'     => $dsn['port'],
    'A2A_PG_DBNAME'   => $dsn['dbname'],
    'A2A_PG_USER'     => $dsn['user'],
    'A2A_PG_PASSWORD' => $dsn['password'],
];

$startTime = microtime(true);

for ($w = 0; $w < $workerCount; $w++) {
    $workerId    = "worker-w{$w}";
    $descriptors = [
        0 => ['pipe', 'r'], // stdin
        1 => ['pipe', 'w'], // stdout
        2 => ['pipe', 'w'], // stderr
    ];

    $process = proc_open(
        ['php', $workerScript],
        $descriptors,
        $pipes,
        __DIR__,
        $env + ['WORKER_ID' => $workerId]
    );

    if (! is_resource($process)) {
        $failures[] = "Failed to start worker {$workerId}";
        continue;
    }

    $workerPids[] = [
        'id'      => $workerId,
        'process' => $process,
        'pipes'   => $pipes,
    ];

    echo "  Started {$workerId}\n";
}

// Collect worker output.
$workerResults = [];
foreach ($workerPids as &$wp) {
    $stdout = stream_get_contents($wp['pipes'][1]);
    $stderr = stream_get_contents($wp['pipes'][2]);
    fclose($wp['pipes'][1]);
    fclose($wp['pipes'][2]);
    fclose($wp['pipes'][0]);

    $exitCode = proc_close($wp['process']);

    $output                   = json_decode($stdout, true);
    $workerResults[$wp['id']] = [
        'exit_code' => $exitCode,
        'stdout'    => $stdout,
        'stderr'    => $stderr,
        'claimed'   => $output['claimed'] ?? [],
        'processed' => $output['processed'] ?? [],
        'error'     => $output['error'] ?? null,
        'debug'     => explode(' | ', $output['debug'] ?? ''),
    ];

    echo "  {$wp['id']} exited with code {$exitCode}\n";
    echo "    stdout: {$stdout}\n";
    if ($stderr !== '') {
        echo "    stderr: {$stderr}\n";
    }
    if ($exitCode !== 0) {
        $failures[] = "Worker {$wp['id']} exited with code {$exitCode}";
    }
}
unset($wp);

$elapsed = microtime(true) - $startTime;
echo "  All workers finished in " . number_format($elapsed, 2) . "s\n";

// ---------------------------------------------------------------------------
// Phase 3: Verify claiming correctness
// ---------------------------------------------------------------------------
echo "\nPhase 3: Verifying claiming correctness\n";

$allClaimed   = [];
$allProcessed = [];
foreach ($workerResults as $workerId => $result) {
    if ($result['error'] !== null) {
        $failures[] = "Worker {$workerId} errored: {$result['error']}";
        continue;
    }
    foreach ($result['claimed'] as $taskId) {
        $allClaimed[$taskId][] = $workerId;
    }
    foreach ($result['processed'] as $taskId) {
        $allProcessed[$taskId] = $workerId;
    }
}

// Each task must be claimed by exactly one worker.
foreach ($taskIds as $taskId) {
    $claimers    = $allClaimed[$taskId] ?? [];
    $claimerList = implode(', ', $claimers);
    check(count($claimers) === 1, "Task {$taskId} claimed by exactly one worker ({$claimerList})", $failures);
}

// All tasks must be processed.
foreach ($taskIds as $taskId) {
    check(isset($allProcessed[$taskId]), "Task {$taskId} processed by a worker", $failures);
}

// ---------------------------------------------------------------------------
// Phase 4: Verify final task states are terminal
// ---------------------------------------------------------------------------
echo "\nPhase 4: Verifying final task states\n";

foreach ($taskIds as $taskId) {
    $record = $store->get($taskId);
    check(
        $record->state === TaskState::Completed,
        "Task {$taskId} is Completed (state={$record->state->value})",
        $failures
    );
    check($record->workerId === null, "Task {$taskId} worker released after completion", $failures);
}

// ---------------------------------------------------------------------------
// Phase 5: Recovery after worker termination
// ---------------------------------------------------------------------------
echo "\nPhase 5: Recovery after worker termination\n";

// Create a task, claim it with a very short (-1 = expired) lease, then
// verify another worker can claim it.
$recoverTaskId = 'task-mw-recover';
$store->create($recoverTaskId, 'ctx-mw', 'demo-agent', 'recovery test', 'msg-recover');

// Claim with an immediately-expired lease (simulates a dead worker).
$deadClaim = $store->claimNext('dead-worker', -1);
check($deadClaim !== null, "Dead worker claimed {$recoverTaskId}", $failures);
check($deadClaim->workerId === 'dead-worker', "Dead worker holds the claim", $failures);

// Another worker should be able to reclaim it (expired lease).
$rescue = $store->claimNext('rescue-worker', 60);
check($rescue !== null, "Rescue worker reclaimed {$recoverTaskId} after lease expiry", $failures);
check($rescue->workerId === 'rescue-worker', "Rescue worker is now the claimer", $failures);
check($rescue->attempts === 2, "Attempts incremented to 2 after reclaim", $failures);

// Complete the recovery task.
$store->transition($recoverTaskId, TaskState::Completed, 'recovered');
check($store->get($recoverTaskId)->state === TaskState::Completed, "Recovery task completed", $failures);

// ---------------------------------------------------------------------------
// Phase 6: Summary
// ---------------------------------------------------------------------------
echo "\n=== Multi-worker test summary ===\n";
if (empty($failures)) {
    echo "ALL CHECKS PASSED\n";
    exit(0);
}

echo count($failures) . " FAILURE(S):\n";
foreach ($failures as $f) {
    echo "  - {$f}\n";
}
exit(1);
