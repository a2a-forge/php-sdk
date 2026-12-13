<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\TaskRecord;

/**
 * Host lifecycle observer for the native execution service (E1, D7).
 *
 * The Mona internal-task mirror subscribes here; CORE itself knows nothing
 * about internal task aggregates.
 */
interface TaskLifecycleListener
{
    /**
     * Called before a new record is created (submit path); returned entries
     * are merged into the record metadata. Mirrors the legacy bridge flow
     * where the internal id must be carried by the record itself.
     *
     * @return array<string, mixed>
     */
    public function prepareMetadata(ExecutionRequest $request, string $taskId): array;

    /**
     * Called after a record transitions state (including terminal saves).
     */
    public function onTransition(TaskRecord $record): void;

    /**
     * Called for every execution event forwarded by the service.
     */
    public function onEvent(TaskRecord $record, ExecutionEvent $event): void;
}
