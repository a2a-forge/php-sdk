<?php

declare(strict_types=1);

namespace A2aForge\Core;

use Throwable;

/**
 * Owner of the native task lifecycle (E1 D7, completed in E2):
 * submit/run/record driving, idempotency, state persistence, resume
 * dispatch and cancellation. Executors only execute; they never touch the
 * store. One service instance serves exactly one agent (E2 §3 routing
 * invariant): executing another agent's record is refused on entry.
 *
 * Behaviour mirrors the legacy executors' observable semantics (idempotent
 * submit by message id, worker must leave tasks terminal, cooperative
 * cancellation) expressed on native types, with the E2 §2 result table,
 * §2.1 cancellation checkpoints, §2.2 synchronous-run contract and §9
 * guarded listener notification.
 */
final readonly class TaskExecutionService
{
    public function __construct(
        private AgentExecutorInterface $executor,
        private TaskStoreInterface $tasks,
        private ?TaskLifecycleListener $listener,
        private string $agentId,
        private ?ListenerFailureHandlerInterface $failureHandler = null,
    ) {
    }

    public function submit(ExecutionRequest $request, ?string $messageId = null): TaskRecord
    {
        return $this->createOrExisting($request, $messageId)[0];
    }

    /**
     * @return array{0: TaskRecord, 1: bool} The record and whether this call created it.
     */
    private function createOrExisting(ExecutionRequest $request, ?string $messageId = null): array
    {
        $messageId ??= $request->message->messageId;

        $existing = $this->tasks->findByMessageId($messageId);
        if ($existing !== null) {
            return [$existing, false];
        }

        $taskId   = $request->taskId ?? Message::newId();
        $metadata = $request->metadata;
        if ($this->listener !== null) {
            // prepareMetadata is deliberately unguarded (E2 §9): it runs
            // before persistence, so its failure propagates while nothing
            // has been written yet.
            $metadata += $this->listener->prepareMetadata($request, $taskId);
        }

        try {
            $this->tasks->create(
                $taskId,
                $request->message->contextId ?? Message::newId(),
                $this->agentId,
                $request->message->plainText(),
                $messageId,
                $metadata,
            );
        } catch (A2aError $e) {
            // Duplicate race (E2 §2.2, shared by submit() and run()):
            // another writer created the task between the probe above and
            // create(). invalidRequest covers both the duplicate-message
            // and duplicate-task collisions with the same code/message
            // shape, so distinguish by re-reading by message ID: a hit
            // means the race was ours to lose quietly; a miss rethrows
            // the original failure (run() may still resolve it as
            // task-id reuse).
            $raced = $this->tasks->findByMessageId($messageId);
            if ($raced !== null) {
                return [$raced, false];
            }

            throw $e;
        }

        return [$this->tasks->get($taskId), true];
    }

    /**
     * Synchronous execution (E2 §2.2).
     *
     * Fresh requests are brought to Working before the executor runs (no
     * synthetic history entries) and the executor's result is finished
     * through the §2 result table. An idempotent hit (same message id)
     * never re-executes: the result is reconstructed from the stored
     * record. Executor failures persist Failed (or Canceled when the
     * cancel flag was observed) and are returned as a Failed result —
     * run() does not throw for executor failures, but genuine persistence
     * failures propagate.
     */
    public function run(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        if ($request->taskId !== null && $this->tasks->has($request->taskId)) {
            $existing = $this->tasks->get($request->taskId);
            $this->assertOwnsRecord($existing);

            if ($existing->state->isTerminal()) {
                $messageId = $request->message->messageId;
                if ($existing->messageId !== null && $existing->messageId !== $messageId) {
                    throw A2aError::unsupportedOperation('Task is in a terminal state.');
                }
            }
        }

        try {
            [$record, $created] = $this->createOrExisting($request);
        } catch (A2aError $e) {
            // Message-id duplicate races are resolved inside
            // createOrExisting() (shared with submit()). What remains is
            // task-id reuse (handler multi-turn: a known task id with a
            // new message) colliding on create() the same way. The
            // existing record is the work to continue, exactly as the
            // legacy executor's run() drove it.
            if ($request->taskId !== null && $this->tasks->has($request->taskId)) {
                $existing = $this->tasks->get($request->taskId);
                $this->assertOwnsRecord($existing);

                if ($existing->state->isTerminal()) {
                    return $this->resultFromRecord($existing);
                }

                return $this->executeFresh($existing, $request, $events);
            }

            throw $e;
        }

        if (! $created) {
            return $this->resultFromRecord($record);
        }

        return $this->executeFresh($record, $request, $events);
    }

    /**
     * Execute one request against a record this service brought (or found)
     * non-terminal: hop Submitted→Working, run the executor, finish
     * through the §2 result table.
     */
    private function executeFresh(TaskRecord $record, ExecutionRequest $request, ?ExecutionEventSink $events): ExecutionResult
    {
        $request = new ExecutionRequest(
            Message::text($request->message->plainText(), $record->contextId, $request->message->messageId),
            $record->taskId,
            $request->acceptedOutputModes,
            $request->blocking,
            $request->metadata,
        );

        $record = $this->tasks->get($record->taskId);
        if ($record->state === TaskState::Submitted) {
            $record = $this->transition($record->taskId, TaskState::Working);
        }

        $sink = new ForwardingEventSink($this->tasks, $record, $events, $this->listener, $this->failureHandler);

        try {
            $result = $this->executor->execute($request, $sink);
        } catch (Throwable $e) {
            if ($e instanceof A2aError && $e->rpcCode === -32005) {
                throw $e;
            }

            $saved = $this->failAfterThrow($record->taskId, $e->getMessage());

            return $this->resultFromRecord($saved);
        }

        $saved = $this->finishWithResult($record, $result);

        if ($saved->state === $result->state) {
            return new ExecutionResult(
                $record->taskId,
                $result->contextId,
                $result->state,
                $result->messages,
                $result->artifacts,
                $result->error,
                $result->metadata,
            );
        }

        return $this->resultFromRecord($saved);
    }

    public function executeRecord(TaskRecord $record, ?ExecutionEventSink $events = null): TaskRecord
    {
        $this->assertOwnsRecord($record);

        if ($this->tasks->isCancelRequested($record->taskId)) {
            return $this->transition($record->taskId, TaskState::Canceled);
        }

        if ($record->state->isTerminal()) {
            return $record;
        }

        $sink = new ForwardingEventSink($this->tasks, $record, $events, $this->listener, $this->failureHandler);

        try {
            $result = $this->executor->execute($this->requestFromRecord($record), $sink);
        } catch (Throwable $e) {
            return $this->failAfterThrow($record->taskId, $e->getMessage());
        }

        return $this->finishWithResult($record, $result);
    }

    public function resumeRecord(TaskRecord $record, ?ExecutionEventSink $events = null): TaskRecord
    {
        $this->assertOwnsRecord($record);

        if ($this->tasks->isCancelRequested($record->taskId)) {
            return $this->transition($record->taskId, TaskState::Canceled);
        }

        if ($record->state->isTerminal()) {
            return $record;
        }

        if (! $this->executor instanceof ResumableAgentExecutorInterface) {
            return $this->transition($record->taskId, TaskState::Failed, '', 'Executor does not support resume');
        }

        $sink = new ForwardingEventSink($this->tasks, $record, $events, $this->listener, $this->failureHandler);

        try {
            $result = $this->executor->resume($this->requestFromRecord($record), $this->priorResult($record), $sink);
        } catch (Throwable $e) {
            return $this->failAfterThrow($record->taskId, $e->getMessage());
        }

        return $this->finishWithResult($record, $result);
    }

    /**
     * Flag the task for cancellation (E2 §2.1).
     *
     * Requested is not observed is not canceled: on a still-Submitted
     * record the store cancels immediately (an actual transition, which
     * notifies); on a Working/paused record only the flag is set — no
     * state change and no listener notification, because nothing about
     * the task's state happened yet. The executing worker observes the
     * flag at its checkpoints and performs the actual transition.
     */
    public function requestCancel(string $taskId): TaskRecord
    {
        $before = $this->tasks->get($taskId)->state;
        $record = $this->tasks->requestCancel($taskId);

        if ($record->state === TaskState::Canceled && $before !== TaskState::Canceled) {
            $this->notifyTransition($record);
        }

        return $record;
    }

    /**
     * Apply the E2 §2 result table to a finished execution.
     *
     * Legal results persist via saveResult (which merges the result
     * metadata delta into the record — delegation correlation keys must
     * survive completion and still-running finishes alike). Results the
     * executor must not return in this position, and known-but-illegal
     * applications, persist a diagnostic and land in Failed without ever
     * applying the illegal edge.
     */
    private function finishWithResult(TaskRecord $record, ExecutionResult $result): TaskRecord
    {
        if ($this->tasks->isCancelRequested($record->taskId)) {
            return $this->transition($record->taskId, TaskState::Canceled);
        }

        $current = $this->tasks->get($record->taskId);
        $target  = $result->state;

        if ($target === TaskState::Unspecified || $target === TaskState::Submitted) {
            return $this->failInvalidResult(
                $current,
                $target,
                $result->error?->getMessage() ?? 'Agent returned a non-final state: ' . $target->value,
            );
        }

        if ($target === TaskState::Rejected && $current->state !== TaskState::Submitted) {
            return $this->failInvalidResult(
                $current,
                $target,
                $result->error?->getMessage() ?? 'Agent returned Rejected after the task left Submitted.',
            );
        }

        if ($current->state->isTerminal()) {
            $this->diagnose($record->taskId, 'state_transition_rejected', [
                'from'   => $current->state->value,
                'to'     => $target->value,
                'reason' => 'Record is already terminal.',
            ]);

            return $current;
        }

        $legal = $current->state->canTransitionTo($target)
            || $current->state->canTransitionTo(TaskState::Working);

        if (! $legal) {
            $this->diagnose($record->taskId, 'state_transition_rejected', [
                'from'   => $current->state->value,
                'to'     => $target->value,
                'reason' => 'No legal edge (direct or via Working) applies this result.',
            ]);

            return $this->transition(
                $record->taskId,
                TaskState::Failed,
                '',
                'Agent result cannot be applied: ' . $current->state->value . ' -> ' . $target->value,
            );
        }

        $saved = $this->tasks->saveResult($result, $this->agentId);
        $this->notifyTransition($saved);

        return $saved;
    }

    private function failInvalidResult(TaskRecord $current, TaskState $target, string $error): TaskRecord
    {
        $this->diagnose($current->taskId, 'executor_result_invalid', [
            'from'   => $current->state->value,
            'to'     => $target->value,
            'reason' => $error,
        ]);

        return $this->transition($current->taskId, TaskState::Failed, '', $error);
    }

    /**
     * The executor stopped by throwing: execution is known-stopped, so the
     * finish checkpoint applies — an observed cancel flag wins over the
     * failure, otherwise the task fails with the executor's message.
     * Genuine persistence failures of the transition itself propagate.
     */
    private function failAfterThrow(string $taskId, string $message): TaskRecord
    {
        if ($this->tasks->isCancelRequested($taskId)) {
            return $this->transition($taskId, TaskState::Canceled);
        }

        $record = $this->tasks->get($taskId);
        $this->tasks->appendEvent($taskId, new ExecutionEvent(
            $taskId,
            $record->contextId,
            ExecutionEventType::StateChanged,
            state: TaskState::Failed,
        ));

        return $this->transition($taskId, TaskState::Failed, '', $message);
    }

    private function transition(string $taskId, TaskState $next, string $text = '', ?string $error = null): TaskRecord
    {
        $record = $this->tasks->transition($taskId, $next, $text, $error);
        $this->notifyTransition($record);

        return $record;
    }

    /**
     * E2 §9: listener failures never alter the persisted outcome. The
     * failure is reported to the optional failure handler exactly once;
     * secondary failures are swallowed so they cannot mask the original.
     */
    private function notifyTransition(TaskRecord $record, string $hook = 'transition'): void
    {
        if ($this->listener === null) {
            return;
        }

        try {
            $this->listener->onTransition($record);
        } catch (Throwable $failure) {
            $this->reportListenerFailure($record, $hook, $failure);
        }
    }

    /**
     * E2 §9 mandatory floor: record the listener failure durably via the
     * store's diagnostic port (bypasses sink/listener, cannot recurse),
     * best-effort — a failing diagnostic append never replaces the
     * original failure or alters the outcome. The optional failure
     * handler is a secondary reporting mechanism only and runs after
     * the durable attempt, so its absence or failure changes nothing.
     */
    private function reportListenerFailure(TaskRecord $record, string $hook, Throwable $failure): void
    {
        try {
            $this->tasks->appendDiagnostic($record->taskId, 'listener_failure', [
                'hook'      => $hook,
                'exception' => $failure::class,
                'message'   => $failure->getMessage(),
            ]);
        } catch (Throwable) {
        }

        if ($this->failureHandler === null) {
            return;
        }

        try {
            $this->failureHandler->onListenerFailure($record, $hook, $failure);
        } catch (Throwable) {
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function diagnose(string $taskId, string $type, array $data): void
    {
        $this->tasks->appendDiagnostic($taskId, $type, $data);
    }

    private function assertOwnsRecord(TaskRecord $record): void
    {
        if ($record->agentId !== $this->agentId) {
            throw new AgentMismatchException($record->agentId, $this->agentId, $record->taskId);
        }
    }

    /**
     * Reconstruct a result from a stored record (idempotent paths).
     * Persistence internals (attempts) never leak into the result; the
     * record's text/artifacts are what a later reader can honestly claim.
     */
    private function resultFromRecord(TaskRecord $record): ExecutionResult
    {
        $metadata = self::toArray($record->metadata);
        unset($metadata['attempts']);

        return new ExecutionResult(
            $record->taskId,
            $record->contextId,
            $record->state,
            messages: $record->text !== '' ? [Message::text($record->text, $record->contextId)] : [],
            artifacts: $record->artifacts,
            error: $record->error !== null ? A2aError::internalError($record->error) : null,
            metadata: $metadata,
        );
    }

    private function requestFromRecord(TaskRecord $record): ExecutionRequest
    {
        return new ExecutionRequest(
            Message::text($record->input, $record->contextId, $record->messageId),
            $record->taskId,
            metadata: self::toArray($record->metadata),
        );
    }

    private function priorResult(TaskRecord $record): ExecutionResult
    {
        return new ExecutionResult(
            $record->taskId,
            $record->contextId,
            $record->state,
            messages: $record->text !== '' ? [Message::text($record->text, $record->contextId)] : [],
            error: $record->error !== null ? A2aError::internalError($record->error) : null,
            metadata: self::toArray($record->metadata),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function toArray(mixed $metadata): array
    {
        if ($metadata instanceof \stdClass) {
            return get_object_vars($metadata);
        }
        return is_array($metadata) ? $metadata : [];
    }
}
