<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * Receiver for native execution events (E1, D7).
 *
 * Delivery semantics are at-least-once. {@see isCancelRequested()} is the
 * cooperative cancellation probe: executors check it between units of work;
 * it never preempts an in-flight call.
 */
interface ExecutionEventSink
{
    public function onEvent(ExecutionEvent $event): void;

    public function isCancelRequested(): bool;
}
