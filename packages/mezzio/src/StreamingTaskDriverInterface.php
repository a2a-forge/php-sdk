<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;

/**
 * Optional host hook that starts execution for a streaming-submitted
 * task.
 *
 * Production streaming handlers submit tasks and then tail the
 * persisted event history; execution itself is owned by the host's
 * task worker (the default topology — no driver configured). A
 * driver exists for hosts that run execution in-process instead:
 * a Swoole host may spawn a coroutine calling
 * `TaskExecutionService::run()` (or `executeRecord()`), and tests
 * may drive execution synchronously. The driver receives the
 * already-submitted record (or, for a continued task, the existing
 * record plus the new request) and must arrange execution through
 * the service — it never becomes a second lifecycle owner, and
 * subscriber disconnects never reach it.
 *
 * Continued-task streaming (existing task id + new message)
 * requires a driver: without one the handlers return
 * UnsupportedOperation instead of tailing a task nobody executes.
 */
interface StreamingTaskDriverInterface
{
    public function drive(TaskExecutionService $service, TaskRecord $record, ExecutionRequest $request): void;
}
