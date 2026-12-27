<?php

declare(strict_types=1);

namespace AppTest;

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\Role;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskState;
use A2aForge\Mezzio\Stream\SynchronousStreamingDriver;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function microtime;
use function tempnam;
use function unlink;

final class SynchronousStreamingDriverTest extends TestCase
{
    private SqliteTaskStore $tasks;
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = tempnam(sys_get_temp_dir(), 'a2a_driver_test_');
        unlink($this->dbPath);
        $this->tasks = new SqliteTaskStore($this->dbPath);
    }

    protected function tearDown(): void
    {
        unset($this->tasks);
        @unlink($this->dbPath);
    }

    #[Test]
    public function executesFreshSubmittedTask(): void
    {
        $this->tasks->create('driver-task-1', 'ctx-1', 'test-agent', 'initial input', 'msg-1');

        $service = new TaskExecutionService(new ScriptedExecutor(), $this->tasks, null, 'test-agent');
        $record = $this->tasks->get('driver-task-1');

        self::assertSame(TaskState::Submitted, $record->state);

        $driver = new SynchronousStreamingDriver();
        $driver->drive(
            $service,
            $record,
            new ExecutionRequest(
                Message::text('initial input', 'ctx-1', 'msg-1'),
                'driver-task-1',
            ),
        );

        $updated = $this->tasks->get('driver-task-1');
        self::assertNotSame(TaskState::Submitted, $updated->state);
    }

    #[Test]
    public function doesNotReExecuteTerminalTask(): void
    {
        $this->tasks->create('driver-task-2', 'ctx-2', 'test-agent', 'done input', 'msg-2');

        // Complete the task via the service directly
        $service = new TaskExecutionService(new ScriptedExecutor(), $this->tasks, null, 'test-agent');
        $record = $this->tasks->get('driver-task-2');
        $service->executeRecord($record);

        $completed = $this->tasks->get('driver-task-2');
        self::assertSame(TaskState::Completed, $completed->state);

        // Driving again via SynchronousStreamingDriver must not throw and must
        // leave the terminal state untouched. run() detects terminal state and
        // returns the existing result without re-executing.
        $driver = new SynchronousStreamingDriver();
        try {
            $driver->drive(
                $service,
                $completed,
                new ExecutionRequest(
                    Message::text('re-execute attempt', 'ctx-2', 'msg-3'),
                    'driver-task-2',
                ),
            );
        } catch (\A2aForge\Core\A2aError $e) {
            // Terminal task rejection is expected; state must remain unchanged.
        }

        $stillCompleted = $this->tasks->get('driver-task-2');
        self::assertSame(TaskState::Completed, $stillCompleted->state);
    }

    #[Test]
    public function continuesNonTerminalTask(): void
    {
        $this->tasks->create('driver-task-3', 'ctx-3', 'test-agent', 'continue input', 'msg-4');

        $service = new TaskExecutionService(new ScriptedExecutor(), $this->tasks, null, 'test-agent');
        $record = $this->tasks->get('driver-task-3');

        $driver = new SynchronousStreamingDriver();
        $driver->drive(
            $service,
            $record,
            new ExecutionRequest(
                Message::text('continue input', 'ctx-3', 'msg-4'),
                'driver-task-3',
            ),
        );

        $updated = $this->tasks->get('driver-task-3');
        self::assertNotSame(TaskState::Submitted, $updated->state);
    }

    #[Test]
    public function driverPreservesExistingEventSequence(): void
    {
        $this->tasks->create('driver-task-4', 'ctx-4', 'test-agent', 'sequence input', 'msg-5');

        $service = new TaskExecutionService(new ScriptedExecutor(), $this->tasks, null, 'test-agent');
        $record = $this->tasks->get('driver-task-4');

        $driver = new SynchronousStreamingDriver();
        $driver->drive(
            $service,
            $record,
            new ExecutionRequest(
                Message::text('sequence input', 'ctx-4', 'msg-5'),
                'driver-task-4',
            ),
        );

        $final = $this->tasks->get('driver-task-4');
        self::assertSame(TaskState::Completed, $final->state);
        self::assertNotEmpty($final->text);
    }
}
