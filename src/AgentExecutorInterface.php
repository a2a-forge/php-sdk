<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * The one synchronous operation a host agent must provide (E1 native port, D7).
 *
 * Persistence and lifecycle are NOT executor responsibilities in the native
 * model; {@see TaskExecutionService} owns them. Executors must not touch
 * task stores directly.
 */
interface AgentExecutorInterface
{
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult;
}
