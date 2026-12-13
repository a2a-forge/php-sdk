<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskWorker;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function str_contains;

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
}
