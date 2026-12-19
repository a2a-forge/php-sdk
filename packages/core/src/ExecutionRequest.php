<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * One unit of A2A work handed to an executor (E1 native contract, D7).
 *
 * Protocol-shaped only: no agent model, no internal agent id, no session id,
 * no tracing types. Caller correlation rides in {@see $metadata}, which CORE
 * never interprets.
 */
final readonly class ExecutionRequest
{
    /**
     * @param list<string>         $acceptedOutputModes Spec MessageConfiguration.acceptedOutputModes.
     * @param array<string, mixed> $metadata            Opaque caller metadata passthrough.
     */
    public function __construct(
        public A2aMessage $message,
        public ?string $taskId = null,
        public array $acceptedOutputModes = [],
        public bool $blocking = true,
        public array $metadata = [],
    ) {
    }
}
