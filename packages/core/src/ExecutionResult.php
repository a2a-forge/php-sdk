<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\A2aError;
use A2aForge\Core\TaskState;

/**
 * Protocol-level execution result (E1 native contract, D7).
 */
final readonly class ExecutionResult
{
    /**
     * @param list<Message>|null $messages
     * @param list<Artifact>|null $artifacts
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $taskId,
        public string $contextId,
        public TaskState $state,
        public ?array $messages = null,
        public ?array $artifacts = null,
        public ?A2aError $error = null,
        public array $metadata = [],
    ) {
    }

    public function isTerminal(): bool
    {
        return $this->state->isTerminal();
    }

    public function text(): string
    {
        if ($this->messages === null) {
            return '';
        }
        foreach ($this->messages as $message) {
            $text = $message->plainText();
            if ($text !== '') {
                return $text;
            }
        }
        return '';
    }
}
