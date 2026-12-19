<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\TaskRecord;
use Throwable;

use function max;

/**
 * Sink used by {@see TaskExecutionService}: persists every event to the task
 * store, notifies the lifecycle listener, forwards downstream, and answers
 * the cooperative cancellation probe from the store. Assigns monotonic
 * per-execution sequence numbers to events that arrive unsequenced.
 */
final class ForwardingEventSink implements ExecutionEventSink
{
    private int $sequence = 0;

    public function __construct(
        private readonly TaskStoreInterface $tasks,
        private readonly TaskRecord $record,
        private readonly ?ExecutionEventSink $downstream = null,
        private readonly ?TaskLifecycleListener $listener = null,
        private readonly ?ListenerFailureHandlerInterface $failureHandler = null,
    ) {
    }

    #[\Override]
    public function onEvent(ExecutionEvent $event): void
    {
        if ($event->sequence === 0) {
            $event = $event->withSequence(++$this->sequence);
        } else {
            $this->sequence = max($this->sequence, $event->sequence);
        }

        $this->tasks->appendEvent($this->record->taskId, $event);
        $this->notifyListener($event);
        $this->notifyDownstream($event);
    }

    /**
     * E2 §9: a throwing listener never alters the persisted event, never
     * fails the execution, and never recurses.
     */
    private function notifyListener(ExecutionEvent $event): void
    {
        if ($this->listener === null) {
            return;
        }

        try {
            $this->listener->onEvent($this->record, $event);
        } catch (Throwable $failure) {
            $this->recordFailure('event', $failure);
        }
    }

    /**
     * The downstream sink (e.g. a stream frame collector or a host event
     * consumer) is held to the same isolation boundary as the listener:
     * its failure is recorded and reported, never propagated into the
     * executor. Persistence already happened, so the event is durable
     * regardless of downstream health.
     */
    private function notifyDownstream(ExecutionEvent $event): void
    {
        if ($this->downstream === null) {
            return;
        }

        try {
            $this->downstream->onEvent($event);
        } catch (Throwable $failure) {
            $this->recordFailure('downstream', $failure);
        }
    }

    /**
     * Shared failure recording for guarded notification call sites
     * (E2 §9): the failure is first recorded durably via the store
     * diagnostic port (bypasses this sink and the listener, best-effort),
     * then reported to the optional failure handler exactly once and
     * swallowed. Failures while recording or reporting are themselves
     * swallowed — neither may reintroduce an exception into execution.
     */
    private function recordFailure(string $hook, Throwable $failure): void
    {
        try {
            $this->tasks->appendDiagnostic($this->record->taskId, 'listener_failure', [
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
            $this->failureHandler->onListenerFailure($this->record, $hook, $failure);
        } catch (Throwable) {
        }
    }

    #[\Override]
    public function isCancelRequested(): bool
    {
        return $this->tasks->isCancelRequested($this->record->taskId);
    }
}
