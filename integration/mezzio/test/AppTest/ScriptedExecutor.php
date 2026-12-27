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
use A2aForge\Core\TaskState;

final class ScriptedExecutor implements AgentExecutorInterface
{
    public static function ok(): self
    {
        return new self();
    }

    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        if ($events !== null) {
            $events->onEvent(new ExecutionEvent(
                taskId: $request->taskId,
                contextId: $request->message->contextId,
                type: ExecutionEventType::StateChanged,
                state: TaskState::Working,
            ));
            $events->onEvent(new ExecutionEvent(
                taskId: $request->taskId,
                contextId: $request->message->contextId,
                type: ExecutionEventType::Message,
                message: new Message('msg-id', Role::Agent, [['text' => 'answer: ' . $request->message->plainText()]], $request->message->contextId),
            ));
            $events->onEvent(new ExecutionEvent(
                taskId: $request->taskId,
                contextId: $request->message->contextId,
                type: ExecutionEventType::StateChanged,
                state: TaskState::Completed,
            ));
        }

        return new ExecutionResult(
            taskId: $request->taskId,
            contextId: $request->message->contextId,
            state: TaskState::Completed,
            messages: [new Message('msg-id', Role::Agent, [['text' => 'answer: ' . $request->message->plainText()]], $request->message->contextId)],
        );
    }
}
