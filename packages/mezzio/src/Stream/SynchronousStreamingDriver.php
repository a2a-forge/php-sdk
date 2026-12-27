<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Stream;

use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskState;
use A2aForge\Mezzio\StreamingTaskDriverInterface;
use Override;

/**
 * Synchronous streaming driver for in-process execution hosts.
 *
 * Runs the executor immediately through {@see TaskExecutionService} so all
 * events are persisted before the SSE stream begins reading. Suitable for
 * single-worker hosts (e.g. SWOOLE_BASE mode) where the executor runs in the
 * same process as the HTTP handler.
 *
 * Not true incremental live streaming: the executor completes first, then the
 * stream tails the persisted event history from cursor 0. For live event
 * delivery during execution, a host must implement its own driver that runs
 * the executor in a background coroutine.
 */
final class SynchronousStreamingDriver implements StreamingTaskDriverInterface
{
    #[Override]
    public function drive(TaskExecutionService $service, TaskRecord $record, ExecutionRequest $request): void
    {
        if ($record->state === TaskState::Submitted) {
            $service->executeRecord($record);
        } else {
            $service->run($request);
        }
    }
}
