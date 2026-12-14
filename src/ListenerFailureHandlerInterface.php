<?php

declare(strict_types=1);

namespace A2aForge\Core;

use Throwable;

/**
 * Optional host callback for lifecycle-listener failures (E2 §9).
 *
 * A throwing {@see TaskLifecycleListener} must never alter a persisted
 * outcome, fail a successful execution, or recurse into itself. The service
 * catches the failure, attempts this handler exactly once, and continues.
 * A failure inside this handler is swallowed: it must not mask the original
 * failure or change the outcome either.
 */
interface ListenerFailureHandlerInterface
{
    /**
     * @param string $hook One of 'transition', 'event', 'run' or 'downstream'
     *                     — the guarded call site that failed.
     */
    public function onListenerFailure(TaskRecord $record, string $hook, Throwable $failure): void;
}
