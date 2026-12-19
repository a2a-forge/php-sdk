<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\ResumableAgentExecutorInterface;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskStoreInterface;
use A2aForge\Core\TaskWorker;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_filter;
use function fclose;
use function file_put_contents;
use function function_exists;
use function is_file;
use function proc_close;
use function proc_open;
use function sprintf;
use function str_contains;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const PHP_BINARY;
use const PHP_SAPI;

final class TaskWorkerTest extends TestCase
{
    private function completingExecutor(): AgentExecutorInterface
    {
        return new class implements AgentExecutorInterface {
            #[Override]
            public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
            {
                return new ExecutionResult(
                    taskId: $request->taskId ?? '',
                    contextId: $request->message->contextId,
                    state: A2aTaskState::Completed,
                    messages: [A2aMessage::text('done', $request->message->contextId)],
                );
            }
        };
    }

    #[Test]
    public function workerClaimsAndCompletesQueuedWork(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService($this->completingExecutor(), $store, null, 'echo-agent');

        $store->create('task-1', 'ctx-1', 'echo-agent', 'hello');

        $lines  = [];
        $worker = new TaskWorker(
            tasks: $store,
            service: $service,
            workerId: 'worker-1',
            leaseSeconds: 120,
            log: static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        self::assertSame(120, $worker->leaseSeconds());
        self::assertTrue($worker->runOnce());

        $record = $store->get('task-1');
        self::assertSame(A2aTaskState::Completed, $record->state);
        self::assertNotSame([], array_filter($lines, static fn (string $l): bool => str_contains($l, 'claimed')));
        self::assertNotSame([], array_filter($lines, static fn (string $l): bool => str_contains($l, 'finished')));
    }

    #[Test]
    public function workerReportsEmptyQueue(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService($this->completingExecutor(), $store, null, 'echo-agent');
        $worker  = new TaskWorker($store, $service, 'worker-1', verbose: false);

        self::assertFalse($worker->runOnce());
        self::assertSame(0, $worker->run(maxTasks: 1));
    }

    #[Test]
    public function workerDoesNotTouchProcessTimeLimit(): void
    {
        // Extraction invariant: TaskWorker must never call set_time_limit();
        // host processes own SAPI settings. Asserted on code lines only
        // (docblocks/comments may legitimately mention the symbol).
        $source = (string) file_get_contents(__DIR__ . '/../src/TaskWorker.php');

        self::assertSame(0, preg_match('/^\s*set_time_limit\s*\(/m', $source));
    }

    #[Test]
    public function resumableWorkerResumesWorkingRecordWithResumeMessages(): void
    {
        $executor = new class implements ResumableAgentExecutorInterface {
            public bool $executeCalled = false;

            public bool $resumeCalled = false;

            #[Override]
            public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
            {
                $this->executeCalled = true;

                return new ExecutionResult(
                    taskId: (string) $request->taskId,
                    contextId: $request->message->contextId,
                    state: A2aTaskState::Completed,
                );
            }

            #[Override]
            public function resume(ExecutionRequest $request, ExecutionResult $prior, ?ExecutionEventSink $events = null): ExecutionResult
            {
                $this->resumeCalled = true;

                return new ExecutionResult(
                    taskId: (string) $request->taskId,
                    contextId: $request->message->contextId,
                    state: A2aTaskState::Completed,
                    messages: [A2aMessage::text('resumed', $request->message->contextId)],
                );
            }
        };

        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService($executor, $store, null, 'echo-agent');
        $store->create('t-resume', 'ctx-1', 'echo-agent', 'hello', null, [
            'resume_messages' => [['role' => 'user', 'text' => 'continue']],
        ]);

        $worker = new TaskWorker($store, $service, 'worker-1', resumable: true, verbose: false);

        self::assertTrue($worker->runOnce());
        self::assertTrue($executor->resumeCalled);
        self::assertFalse($executor->executeCalled);
        self::assertSame(A2aTaskState::Completed, $store->get('t-resume')->state);
    }

    #[Test]
    public function workerReclaimsOrphanedWorkingTaskWithoutLease(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService($this->completingExecutor(), $store, null, 'echo-agent');

        // A worker died mid-execution: Working, no lease owner. The record is
        // claimable again (restart recovery), exactly as with an expired lease.
        $store->saveResult(new ExecutionResult(
            taskId: 't-orphan',
            contextId: 'ctx-1',
            state: A2aTaskState::Working,
            messages: [A2aMessage::text('partial', 'ctx-1')],
        ), 'echo-agent');

        $worker = new TaskWorker($store, $service, 'worker-1', verbose: false);

        self::assertTrue($worker->runOnce());

        $record = $store->get('t-orphan');
        self::assertSame(A2aTaskState::Completed, $record->state);
        // The reclaiming claim is the first attempt; the terminal
        // transition releases worker/lease again.
        self::assertSame(1, $record->attempts);
        self::assertNull($record->workerId);
    }

    #[Test]
    public function executorFailurePersistsFailedAndWorkerReportsIt(): void
    {
        $executor = new class implements AgentExecutorInterface {
            #[Override]
            public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
            {
                throw new RuntimeException('executor exploded');
            }
        };

        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService($executor, $store, null, 'echo-agent');
        $store->create('t-fail', 'ctx-1', 'echo-agent', 'hello');

        $lines  = [];
        $worker = new TaskWorker(
            $store,
            $service,
            'worker-1',
            log: static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        self::assertTrue($worker->runOnce());
        self::assertSame(A2aTaskState::Failed, $store->get('t-fail')->state);
        self::assertNotSame([], array_filter(
            $lines,
            static fn (string $l): bool => str_contains($l, 'TASK_STATE_FAILED'),
        ));
    }

    #[Test]
    public function loopSurvivesStoreFailureAndProcessesLaterWork(): void
    {
        $inner   = new InMemoryTaskStore();
        $store   = new FlakyClaimStore($inner);
        $service = new TaskExecutionService($this->completingExecutor(), $inner, null, 'echo-agent');
        $inner->create('t-1', 'ctx-1', 'echo-agent', 'hello');

        $lines  = [];
        $worker = new TaskWorker(
            $store,
            $service,
            'worker-1',
            idleSleepMs: 1,
            log: static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        self::assertSame(1, $worker->run(stopAtSeconds: 0.25));
        self::assertSame(A2aTaskState::Completed, $inner->get('t-1')->state);
        self::assertNotSame([], array_filter(
            $lines,
            static fn (string $l): bool => str_contains($l, 'loop error'),
        ));
    }

    #[Test]
    public function injectedLoggerReceivesMessagesEvenWhenNotVerbose(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService($this->completingExecutor(), $store, null, 'echo-agent');
        $store->create('t-1', 'ctx-1', 'echo-agent', 'hello');

        $lines  = [];
        $worker = new TaskWorker(
            $store,
            $service,
            'worker-1',
            verbose: false,
            log: static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        self::assertTrue($worker->runOnce());
        self::assertNotSame([], $lines);
    }

    #[Test]
    public function throwingLoggerCannotBreakTheWorkerOrMaskTheOutcome(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService($this->completingExecutor(), $store, null, 'echo-agent');
        $store->create('t-1', 'ctx-1', 'echo-agent', 'hello');

        $worker = new TaskWorker(
            $store,
            $service,
            'worker-1',
            idleSleepMs: 1,
            log: static function (string $line): void {
                throw new RuntimeException('sink down');
            },
        );

        self::assertTrue($worker->runOnce());
        self::assertSame(A2aTaskState::Completed, $store->get('t-1')->state);
        self::assertSame(0, $worker->run(maxTasks: 1));
    }

    #[Test]
    public function verboseWorkerWithoutLoggerWritesToStderr(): void
    {
        if (PHP_SAPI !== 'cli' || ! function_exists('proc_open')) {
            self::markTestIncomplete('STDERR capture requires CLI SAPI and proc_open');
        }

        $script = sys_get_temp_dir() . '/a2a-worker-stderr-' . uniqid('', true) . '.php';
        $code   = <<<'PHP'
            <?php
            require %s;
            $executor = new class implements \A2aForge\Core\AgentExecutorInterface {
                public function execute(
                    \A2aForge\Core\ExecutionRequest $request,
                    ?\A2aForge\Core\ExecutionEventSink $events = null,
                ): \A2aForge\Core\ExecutionResult {
                    return new \A2aForge\Core\ExecutionResult(
                        taskId: (string) $request->taskId,
                        contextId: $request->message->contextId,
                        state: \A2aForge\Core\A2aTaskState::Completed,
                    );
                }
            };
            $store = new \A2aForge\Core\InMemoryTaskStore();
            $service = new \A2aForge\Core\TaskExecutionService($executor, $store, null, 'echo-agent');
            $store->create('t-stderr', 'ctx-1', 'echo-agent', 'hello');
            $worker = new \A2aForge\Core\TaskWorker($store, $service, 'worker-9');
            $worker->runOnce();
            PHP;
        file_put_contents($script, sprintf($code, var_export(__DIR__ . '/../vendor/autoload.php', true)));

        try {
            $process  = proc_open(
                [PHP_BINARY, $script],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            self::assertSame(
                0,
                $exitCode,
                sprintf(
                    'Subprocess exited with code %d. STDOUT: %s STDERR: %s',
                    $exitCode,
                    $stdout,
                    $stderr,
                ),
            );
        } finally {
            if (is_file($script)) {
                unlink($script);
            }
        }

        self::assertStringContainsString('[a2a-worker worker-9] claimed t-stderr', $stderr);
        self::assertStringNotContainsString('claimed', $stdout);
    }
}

/** Store decorator whose first claimNext() fails, then delegates normally. */
final class FlakyClaimStore implements TaskStoreInterface
{
    private bool $failed = false;

    public function __construct(private readonly InMemoryTaskStore $inner)
    {
    }

    #[Override]
    public function claimNext(string $workerId, int $leaseSeconds = 60): ?TaskRecord
    {
        if (! $this->failed) {
            $this->failed = true;

            throw new RuntimeException('database unavailable');
        }

        return $this->inner->claimNext($workerId, $leaseSeconds);
    }

    #[Override]
    public function create(
        string $taskId,
        string $contextId,
        string $agentId,
        string $input,
        ?string $messageId = null,
        array $metadata = [],
    ): void {
        $this->inner->create($taskId, $contextId, $agentId, $input, $messageId, $metadata);
    }

    #[Override]
    public function get(string $taskId): TaskRecord
    {
        return $this->inner->get($taskId);
    }

    #[Override]
    public function has(string $taskId): bool
    {
        return $this->inner->has($taskId);
    }

    #[Override]
    public function all(int $limit = 50, string $after = ''): array
    {
        return $this->inner->all($limit, $after);
    }

    #[Override]
    public function saveResult(ExecutionResult $result, string $agentId): TaskRecord
    {
        return $this->inner->saveResult($result, $agentId);
    }

    #[Override]
    public function findByMessageId(string $messageId): ?TaskRecord
    {
        return $this->inner->findByMessageId($messageId);
    }

    #[Override]
    public function transition(string $taskId, A2aTaskState $next, string $text = '', ?string $error = null): TaskRecord
    {
        return $this->inner->transition($taskId, $next, $text, $error);
    }

    #[Override]
    public function appendEvent(string $taskId, ExecutionEvent $event): void
    {
        $this->inner->appendEvent($taskId, $event);
    }

    #[Override]
    public function appendDiagnostic(string $taskId, string $type, array $data): void
    {
        $this->inner->appendDiagnostic($taskId, $type, $data);
    }

    #[Override]
    public function requestCancel(string $taskId): TaskRecord
    {
        return $this->inner->requestCancel($taskId);
    }

    #[Override]
    public function isCancelRequested(string $taskId): bool
    {
        return $this->inner->isCancelRequested($taskId);
    }

    #[Override]
    public function heartbeat(string $taskId, string $workerId, int $leaseSeconds = 60): bool
    {
        return $this->inner->heartbeat($taskId, $workerId, $leaseSeconds);
    }

    #[Override]
    public function purgeExpiredTerminalTasks(int $retentionDays = 30): int
    {
        return $this->inner->purgeExpiredTerminalTasks($retentionDays);
    }
}
