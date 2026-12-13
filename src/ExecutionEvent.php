<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\A2aTaskState;

/**
 * One native execution event (E1, D7). Delivery is at-least-once: sinks must
 * tolerate duplicates; {@see $sequence} is monotonic per execution and is
 * assigned by the emitting service layer.
 */
final readonly class ExecutionEvent
{
    /**
     * @param array<string, mixed> $artifact Spec Artifact array for ArtifactUpdate events.
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $taskId,
        public string $contextId,
        public ExecutionEventType $type,
        public ?A2aTaskState $state = null,
        public ?A2aMessage $message = null,
        public ?array $artifact = null,
        public int $sequence = 0,
        public array $metadata = [],
    ) {
    }

    public function withSequence(int $sequence): self
    {
        return new self(
            $this->taskId,
            $this->contextId,
            $this->type,
            $this->state,
            $this->message,
            $this->artifact,
            $sequence,
            $this->metadata,
        );
    }
}
