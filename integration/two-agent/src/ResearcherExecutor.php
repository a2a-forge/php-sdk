<?php

declare(strict_types=1);

namespace A2aForge\Harness;

use A2aForge\Core\A2aError;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\Artifact;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use Override;
use RuntimeException;

use function str_contains;
use function trim;
use function usleep;

/**
 * Deterministic researcher double for the live harness. Behaviour is
 * scripted by keywords in the input text so tests stay reproducible with
 * no LLM and no randomness:
 *
 * - contains "crash"  -> throws (protocol-level executor failure)
 * - contains "fail"   -> returns a Failed result
 * - contains "hold"   -> runs ~4s, cooperatively stopping on cancel
 * - contains "delay"  -> runs ~2s, then answers
 * - anything else     -> answers immediately
 */
final class ResearcherExecutor implements AgentExecutorInterface
{
    #[Override]
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        $taskId    = $request->taskId ?? 'researcher-task';
        $contextId = $request->message->contextId;
        $input     = trim($request->message->plainText());

        $events?->onEvent(new ExecutionEvent(
            $taskId,
            $contextId,
            ExecutionEventType::StateChanged,
            state: TaskState::Working,
        ));

        if (str_contains($input, 'crash')) {
            throw new RuntimeException('researcher exploded (scripted)');
        }

        if (str_contains($input, 'fail')) {
            $events?->onEvent(new ExecutionEvent(
                $taskId,
                $contextId,
                ExecutionEventType::StateChanged,
                state: TaskState::Failed,
            ));
            return new ExecutionResult(
                $taskId,
                $contextId,
                TaskState::Failed,
                [Message::text('researcher refused (scripted failure)', $contextId)],
                error: A2aError::internalError('researcher refused (scripted failure)'),
            );
        }

        if (str_contains($input, 'hold')) {
            if ($this->sleepCancellable(4.0, $events)) {
                return new ExecutionResult(
                    $taskId,
                    $contextId,
                    TaskState::Canceled,
                    [Message::text('research held and was canceled', $contextId)],
                );
            }
        } else if (str_contains($input, 'delay')) {
            usleep(2_000_000);

            $events?->onEvent(new ExecutionEvent(
                $taskId,
                $contextId,
                ExecutionEventType::StateChanged,
                state: TaskState::Completed,
            ));
        } else {
            $events?->onEvent(new ExecutionEvent(
                $taskId,
                $contextId,
                ExecutionEventType::StateChanged,
                state: TaskState::Completed,
            ));
        }

        return new ExecutionResult(
            $taskId,
            $contextId,
            TaskState::Completed,
            [Message::text('research: ' . $input, $contextId)],
            artifacts: [new Artifact(
                artifactId: $taskId,
                parts: [new TextPart('research: ' . $input)],
                name: 'result',
            )],
        );
    }

    /**
     * Sleeps in 50ms slices so cooperative cancellation is observed
     * promptly. Returns true when cancellation was requested.
     */
    private function sleepCancellable(float $seconds, ?ExecutionEventSink $events): bool
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            if ($events !== null && $events->isCancelRequested()) {
                return true;
            }

            usleep(50_000);
        }

        return $events !== null && $events->isCancelRequested();
    }
}
