<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskStoreInterface;
use Override;
use Throwable;

use function fwrite;
use function max;
use function microtime;
use function sprintf;
use function usleep;

use const PHP_EOL;
use const STDERR;

/**
 * Drains the task queue in a process of its own.
 *
 * This is the reason the asynchronous path is durable. The request-serving
 * process only ever writes a task and returns; a separate process claims it,
 * runs the agent and records the outcome. If the web process dies mid-request the
 * work survives, because it was never in the web process to begin with.
 *
 * Execution is at-least-once, not exactly-once. A worker that dies while holding
 * a task loses its lease, the task becomes claimable again, and another attempt
 * runs it. That is the deliberate trade: without leases a crashed worker would
 * strand the task forever, and exactly-once would require the two-phase commit
 * that a SQLite task store has no business pretending to offer.
 *
 * E2 §1/§3: the worker always claims and then drives the claimed record
 * through the native {@see TaskExecutionService} (single persistence owner).
 * The coordinator auto-resume dispatch (Working + resume context on a
 * resumable executor) is preserved here, where the legacy coordinator
 * wrapper used to perform it.
 *
 * Process-level settings (PHP time limits, signal handling) are the
 * host process's responsibility; this class never calls
 * `set_time_limit()`. Log output goes to the injected callable when
 * given, otherwise to STDERR when verbose.
 *
 * Logging contract: an injected sink receives every message regardless
 * of $verbose (supplying a sink is the opt-in); without a sink, $verbose
 * gates STDERR output. Sink failures are swallowed — diagnostics must
 * never break the worker loop or mask a task outcome.
 */
final readonly class TaskWorker
{
    /**
     * @param null|callable(string): void $log Optional log sink. When
     *        given it receives every message (even with $verbose=false);
     *        when null, verbose logging writes to STDERR — the
     *        pre-extraction behavior. Sink exceptions are swallowed.
     */
    public function __construct(
        private TaskStoreInterface $tasks,
        private TaskExecutionService $service,
        private string $workerId,
        private int $leaseSeconds = 60,
        private int $idleSleepMs = 500,
        private bool $verbose = true,
        private bool $resumable = false,
        private mixed $log = null,
    ) {
    }

    /**
     * The lease this worker takes on every task it claims.
     *
     * Exposed so an operator (and a test) can confirm the running configuration
     * clears the executor's time limit rather than trusting the default.
     */
    public function leaseSeconds(): int
    {
        return $this->leaseSeconds;
    }

    /**
     * Claim and run at most one task.
     *
     * @return bool True when a task was claimed, false when the queue was empty.
     */
    public function runOnce(): bool
    {
        $record = $this->tasks->claimNext($this->workerId, $this->leaseSeconds);

        if (! $record instanceof TaskRecord) {
            return false;
        }

        $this->log(sprintf('claimed %s (attempt %d)', $record->taskId, $record->attempts));

        $taskId = $record->taskId;

        // Every progress event is a checkpoint, so it is the natural place
        // to renew the lease. An agent that emits nothing for longer than
        // the lease loses it and its work may be retried elsewhere; that is
        // the intended at-least-once behaviour.
        $sink = new class ($this->tasks, $taskId, $this->workerId, $this->leaseSeconds) implements ExecutionEventSink {
            public function __construct(
                private readonly TaskStoreInterface $tasks,
                private readonly string $taskId,
                private readonly string $workerId,
                private readonly int $leaseSeconds,
            ) {
            }

            #[Override]
            public function onEvent(ExecutionEvent $event): void
            {
                $this->tasks->heartbeat($this->taskId, $this->workerId, $this->leaseSeconds);
            }

            #[Override]
            public function isCancelRequested(): bool
            {
                return $this->tasks->isCancelRequested($this->taskId);
            }
        };

        $finished = $record->state === TaskState::Working
            && $this->resumable
            && (is_array($record->metadata) && isset($record->metadata['resume_messages']))
            ? $this->service->resumeRecord($record, $sink)
            : $this->service->executeRecord($record, $sink);

        $this->log(sprintf('finished %s as %s', $taskId, $finished->state->value));

        return true;
    }

    /**
     * Loop until the queue is empty, the deadline passes, or a task limit is hit.
     *
     * The deadline and limit exist so the worker is testable and so an operator
     * can run a one-shot drain instead of a daemon.
     *
     * @return int Number of tasks processed.
     */
    public function run(?int $maxTasks = null, ?float $stopAtSeconds = null): int
    {
        // NOTE: no set_time_limit(0) here — a long-running host process
        // owns its SAPI limits. Bounded runs (maxTasks/stopAt) are the
        // testable, library-safe default.
        $processed = 0;
        $deadline  = $stopAtSeconds === null ? null : microtime(true) + $stopAtSeconds;

        while ($maxTasks === null || $processed < $maxTasks) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                $this->log('deadline reached');

                break;
            }

            try {
                $ran = $this->runOnce();
            } catch (Throwable $e) {
                // A failure outside task execution (a dead database, a broken
                // container) must not kill the worker, or one bad poll would
                // silently stop all delegated work.
                $this->log('loop error: ' . $e->getMessage());
                $ran = false;
            }

            if ($ran) {
                $processed++;

                continue;
            }

            if ($maxTasks !== null) {
                // Bounded run: stop as soon as there is nothing left to do.
                break;
            }

            // Unbounded run: idle-poll until a task shows up or we are stopped.
            $this->sleep();
        }

        return $processed;
    }

    private function sleep(): void
    {
        usleep(max(1, $this->idleSleepMs) * 1000);
    }

    private function log(string $message): void
    {
        if ($this->log !== null) {
            try {
                ($this->log)($message);
            } catch (Throwable) {
                // Swallowed by contract: a broken sink must not kill the
                // loop, abort runOnce(), or mask the task outcome.
            }

            return;
        }

        if (! $this->verbose) {
            return;
        }

        // stderr keeps the log out of anything a caller might parse from stdout.
        fwrite(STDERR, sprintf('[a2a-worker %s] %s%s', $this->workerId, $message, PHP_EOL));
    }
}
