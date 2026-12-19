<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\A2aError;
use A2aForge\Core\A2aTaskState;

/**
 * Protocol-level execution result (E1 native contract, D7).
 *
 * Carries the full A2A response surface — state, messages, artifacts, error —
 * instead of flattening to text. Persistence/lease data never appears here;
 * it lives on the task record.
 */
final readonly class ExecutionResult
{
    /**
     * @param list<A2aMessage>           $messages
     * @param list<array<string, mixed>> $artifacts Spec Artifact arrays (DTO-isation deferred beyond E1).
     * @param array<string, mixed>       $metadata
     */
    public function __construct(
        public string $taskId,
        public string $contextId,
        public A2aTaskState $state,
        public array $messages = [],
        public array $artifacts = [],
        public ?A2aError $error = null,
        public array $metadata = [],
    ) {
    }

    public function isTerminal(): bool
    {
        return $this->state->isTerminal();
    }

    /**
     * Text of the first agent message, or '' — convenience only.
     */
    public function text(): string
    {
        foreach ($this->messages as $message) {
            $text = $message->plainText();
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }
}
