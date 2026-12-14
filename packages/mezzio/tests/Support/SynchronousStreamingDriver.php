<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Support;

use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;
use A2aForge\Mezzio\StreamingTaskDriverInterface;
use Override;

/**
 * Test driver: executes synchronously through the service at
 * submit time, so the persisted history is complete before the
 * response body is read. Production hosts use a worker process
 * (or a coroutine driver) instead.
 */
final class SynchronousStreamingDriver implements StreamingTaskDriverInterface
{
    public int $driveCount = 0;

    #[Override]
    public function drive(TaskExecutionService $service, TaskRecord $record, ExecutionRequest $request): void
    {
        $this->driveCount++;

        // Freshly submitted records execute via executeRecord()
        // (run() would treat the submit as an idempotent hit and
        // return without executing). Continued turns go through
        // run(), whose duplicate-task path drives the new turn.
        if ($record->state === \A2aForge\Core\A2aTaskState::Submitted) {
            $service->executeRecord($record);
        } else {
            $service->run($request);
        }
    }
}
