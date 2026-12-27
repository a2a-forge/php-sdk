<?php

declare(strict_types=1);

namespace App\Agent;

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\Artifact;
use A2aForge\Core\DataPart;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\RawFilePart;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\UrlFilePart;
use RuntimeException;

final class DemoAgentExecutor implements AgentExecutorInterface
{
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        $taskId = $request->taskId
            ?? throw new RuntimeException('The worker must provide a task id to the executor.');

        $contextId = $request->message->contextId;
        $messageId = $request->message->messageId;
        $input = trim($request->message->plainText());

        // TCK special scenarios: detect by message ID prefix.
        // The TCK appends "-{session}-{transport}" to the base prefix, so
        // str_contains is used for matching rather than exact equality.
        if ($messageId !== null && str_contains($messageId, 'tck-artifact-text')) {
            return new ExecutionResult(
                taskId: $taskId,
                contextId: $contextId,
                state: TaskState::Completed,
                messages: null,
                artifacts: [
                    new Artifact('tck-text-artifact', [new TextPart('Generated text content')]),
                ],
            );
        }

        if ($messageId !== null && str_contains($messageId, 'tck-artifact-file-url')) {
            return new ExecutionResult(
                taskId: $taskId,
                contextId: $contextId,
                state: TaskState::Completed,
                messages: null,
                artifacts: [
                    new Artifact('tck-file-url-artifact', [new UrlFilePart('https://example.com/output.txt', null, 'output.txt', 'text/plain')]),
                ],
            );
        }

        if ($messageId !== null && str_contains($messageId, 'tck-artifact-file')) {
            return new ExecutionResult(
                taskId: $taskId,
                contextId: $contextId,
                state: TaskState::Completed,
                messages: null,
                artifacts: [
                    new Artifact('tck-file-artifact', [new RawFilePart('tck', null, 'output.txt', 'text/plain')]),
                ],
            );
        }

        if ($messageId !== null && str_contains($messageId, 'tck-artifact-data')) {
            return new ExecutionResult(
                taskId: $taskId,
                contextId: $contextId,
                state: TaskState::Completed,
                messages: null,
                artifacts: [
                    new Artifact('tck-data-artifact', [new DataPart(['key' => 'value', 'count' => 42], null, null, 'application/json')]),
                ],
            );
        }

        if ($messageId !== null && str_contains($messageId, 'tck-message-response')) {
            return new ExecutionResult(
                taskId: $taskId,
                contextId: $contextId,
                state: TaskState::Completed,
                messages: [Message::text('Direct message response', $contextId, role: 'agent')],
                artifacts: null,
            );
        }

        if ($messageId !== null && str_contains($messageId, 'tck-input-required')) {
            return new ExecutionResult(
                taskId: $taskId,
                contextId: $contextId,
                state: TaskState::InputRequired,
                messages: null,
                artifacts: null,
            );
        }

        if ($messageId !== null && str_contains($messageId, 'tck-complete-task')) {
            if ($events !== null) {
                $events->onEvent(new ExecutionEvent(
                    taskId: $taskId,
                    contextId: $contextId,
                    type: ExecutionEventType::StateChanged,
                    state: TaskState::Working,
                ));
                $events->onEvent(new ExecutionEvent(
                    taskId: $taskId,
                    contextId: $contextId,
                    type: ExecutionEventType::ArtifactUpdate,
                    artifact: new Artifact('assistant', [new TextPart('Hello from TCK')]),
                    artifactAppend: false,
                    artifactLastChunk: true,
                ));
                $events->onEvent(new ExecutionEvent(
                    taskId: $taskId,
                    contextId: $contextId,
                    type: ExecutionEventType::StateChanged,
                    state: TaskState::Completed,
                ));
            }

            return new ExecutionResult(
                taskId: $taskId,
                contextId: $contextId,
                state: TaskState::Completed,
                messages: null,
                artifacts: [
                    new Artifact('assistant', [new TextPart('Hello from TCK')]),
                ],
            );
        }

        // Default demo behavior: echo the input with a friendly reply.
        $reply = sprintf(
            'Hello! I am the A2A Forge demo agent running on Mezzio. I received your message: "%s". The request was processed by a separate SQLite-backed worker.',
            $input,
        );

        if ($events !== null) {
            $events->onEvent(new ExecutionEvent(
                taskId: $taskId,
                contextId: $contextId,
                type: ExecutionEventType::StateChanged,
                state: TaskState::Working,
            ));

            $chunks = preg_split('/(\s+)/u', $reply, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$reply];
            $chunkCount = count($chunks);

            foreach ($chunks as $index => $chunk) {
                if ($events->isCancelRequested()) {
                    $events->onEvent(new ExecutionEvent(
                        taskId: $taskId,
                        contextId: $contextId,
                        type: ExecutionEventType::StateChanged,
                        state: TaskState::Canceled,
                    ));

                    return new ExecutionResult($taskId, $contextId, TaskState::Canceled);
                }

                $events->onEvent(new ExecutionEvent(
                    taskId: $taskId,
                    contextId: $contextId,
                    type: ExecutionEventType::ArtifactUpdate,
                    artifact: new Artifact('demo-response', [new TextPart($chunk)]),
                    artifactAppend: $index > 0,
                    artifactLastChunk: $index === $chunkCount - 1,
                ));
            }

            $events->onEvent(new ExecutionEvent(
                taskId: $taskId,
                contextId: $contextId,
                type: ExecutionEventType::StateChanged,
                state: TaskState::Completed,
            ));
        }

        $message = new Message(
            Message::newId(),
            Role::Agent,
            [['text' => $reply]],
            $contextId,
        );

        return new ExecutionResult(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Completed,
            messages: [$message],
            artifacts: [new Artifact('demo-response', [new TextPart($reply)])],
        );
    }
}
