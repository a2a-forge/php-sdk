<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * OPTIONAL capability: subscribe to an existing task's event
 * stream (A2A SubscribeToTask). Distinct from streaming message
 * submission ({@see StreamingA2aClientInterface}): subscription
 * is addressed by task id, begins from the server's current task
 * snapshot, and never creates work.
 *
 * Delivery mirrors the streaming contract: decoded events are
 * pushed to the sink as frames arrive, the transport is closed
 * when the sink reports cancellation via
 * {@see ExecutionEventSink::isCancelRequested()} (client-side
 * unsubscribe only — never a remote task cancellation), and the
 * returned result is the last observed task state. Remote
 * failures become a Failed result with categorized metadata,
 * never a thrown protocol exception.
 */
interface TaskSubscriptionClientInterface
{
    public function subscribeToTask(string $taskId, string $contextId, ExecutionEventSink $events): ExecutionResult;
}
