<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * OPTIONAL capability: the executor can resume a previously interrupted or
 * delegated execution instead of restarting it (E1 native port, D7).
 *
 * Not every executor supports resumability; consumers must feature-detect
 * with instanceof rather than assume it.
 */
interface ResumableAgentExecutorInterface extends AgentExecutorInterface
{
    public function resume(ExecutionRequest $request, ExecutionResult $prior, ?ExecutionEventSink $events = null): ExecutionResult;
}
