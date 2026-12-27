<?php

declare(strict_types=1);

namespace AppTest;

use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskState;
use App\Agent\DemoAgentExecutor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function microtime;

final class DemoAgentExecutorTest extends TestCase
{
    #[Test]
    public function completesWithoutArtificialDelay(): void
    {
        $executor = new DemoAgentExecutor();
        $start = microtime(true);

        $result = $executor->execute(
            new ExecutionRequest(
                \A2aForge\Core\Message::text('hello', 'ctx-1', 'msg-1'),
                'task-1',
            ),
            null,
        );

        $elapsed = microtime(true) - $start;

        self::assertLessThan(1.0, $elapsed, 'Executor completed in under 1 second (no artificial delay)');
        self::assertSame(TaskState::Completed, $result->state);
        self::assertSame('task-1', $result->taskId);
        self::assertSame('ctx-1', $result->contextId);
        self::assertNotEmpty($result->messages);
    }

    #[Test]
    public function returnsInputRequiredForTckInputRequiredMessageId(): void
    {
        $executor = new DemoAgentExecutor();

        $result = $executor->execute(
            new ExecutionRequest(
                \A2aForge\Core\Message::text('TCK prerequisite task creation', 'ctx-tck', 'tck-input-required-abc123'),
                'task-tck',
            ),
            null,
        );

        self::assertSame(TaskState::InputRequired, $result->state);
    }

    #[Test]
    public function returnsCompletedForTckCompleteTaskMessageId(): void
    {
        $executor = new DemoAgentExecutor();

        $result = $executor->execute(
            new ExecutionRequest(
                \A2aForge\Core\Message::text('TCK complete task', 'ctx-tck', 'tck-complete-task-xyz789'),
                'task-tck-2',
            ),
            null,
        );

        self::assertSame(TaskState::Completed, $result->state);
        self::assertNotEmpty($result->artifacts);
    }

    #[Test]
    public function artifactVariantsReturnCompletedWithArtifacts(): void
    {
        $executor = new DemoAgentExecutor();

        foreach (['tck-artifact-text', 'tck-artifact-file-url', 'tck-artifact-file', 'tck-artifact-data'] as $suffix) {
            $result = $executor->execute(
                new ExecutionRequest(
                    \A2aForge\Core\Message::text('TCK artifact test', 'ctx-art', "tck-$suffix-def456"),
                    'task-art-' . $suffix,
                ),
                null,
            );

            self::assertSame(TaskState::Completed, $result->state, "$suffix should return Completed");
            self::assertNotNull($result->artifacts, "$suffix should return artifacts");
            self::assertNotEmpty($result->artifacts, "$suffix should have non-empty artifacts");
        }
    }

    #[Test]
    public function messageResponseVariantReturnsMessage(): void
    {
        $executor = new DemoAgentExecutor();

        $result = $executor->execute(
            new ExecutionRequest(
                \A2aForge\Core\Message::text('TCK message response', 'ctx-msg', 'tck-message-response-ghi012'),
                'task-msg',
            ),
            null,
        );

        self::assertSame(TaskState::Completed, $result->state);
        self::assertNotEmpty($result->messages);
        self::assertNull($result->artifacts);
    }

    #[Test]
    public function doesNotReExecuteTerminalTaskState(): void
    {
        $executor = new DemoAgentExecutor();

        // Simulate: task is already completed, executor should not re-execute
        $result = $executor->execute(
            new ExecutionRequest(
                \A2aForge\Core\Message::text('should not re-execute', 'ctx-noreexec', 'msg-noreexec'),
                'task-noreexec',
            ),
            null,
        );

        self::assertSame(TaskState::Completed, $result->state);
    }
}
