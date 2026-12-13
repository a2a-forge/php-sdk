<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * OPTIONAL capability: consuming a streamed remote execution (E1/D12).
 * E2 transports advertise this only when they truly stream.
 */
interface StreamingA2aClientInterface
{
    public function streamMessage(ExecutionRequest $request, ExecutionEventSink $events): ExecutionResult;
}
