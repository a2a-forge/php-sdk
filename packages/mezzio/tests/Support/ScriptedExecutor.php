<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Support;

use A2aForge\Core\A2aError;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use Override;
use RuntimeException;

/**
 * Scripted CORE executor double: echoes the input as `answer: {input}`,
 * emitting the Working/Message/Completed event sequence the streaming
 * bindings render. Variants fail or throw instead.
 */
final class ScriptedExecutor implements AgentExecutorInterface
{
    public const MODE_OK     = 'ok';
    public const MODE_FAILED = 'failed';
    public const MODE_THROWS = 'throws';

    public int $runCount = 0;

    public function __construct(
        private readonly string $mode = self::MODE_OK,
    ) {
    }

    public static function ok(): self
    {
        return new self(self::MODE_OK);
    }

    public static function failed(): self
    {
        return new self(self::MODE_FAILED);
    }

    public static function throwing(): self
    {
        return new self(self::MODE_THROWS);
    }

    #[Override]
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        $this->runCount++;

        $taskId    = $request->taskId ?? 'generated';
        $contextId = $request->message->contextId;
        $answer    = 'answer: ' . $request->message->plainText();

        if ($this->mode === self::MODE_THROWS) {
            throw new RuntimeException('agent exploded');
        }

        if ($this->mode === self::MODE_FAILED) {
            return new ExecutionResult(
                $taskId,
                $contextId,
                TaskState::Failed,
                messages: [Message::text('boom', $contextId)],
                error: A2aError::internalError('boom'),
            );
        }

        $events?->onEvent(new ExecutionEvent(
            $taskId,
            $contextId,
            ExecutionEventType::StateChanged,
            state: TaskState::Working,
        ));
        $events?->onEvent(new ExecutionEvent(
            $taskId,
            $contextId,
            ExecutionEventType::Message,
            message: Message::text($answer, $contextId),
        ));
        $events?->onEvent(new ExecutionEvent(
            $taskId,
            $contextId,
            ExecutionEventType::StateChanged,
            state: TaskState::Completed,
        ));

        return new ExecutionResult(
            $taskId,
            $contextId,
            TaskState::Completed,
            messages: [Message::text($answer, $contextId)],
        );
    }
}
