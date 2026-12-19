<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\A2aError;

/**
 * Single-card in-memory provider — the common external-host case (E1, D9).
 */
final readonly class StaticAgentCardProvider implements AgentCardProviderInterface
{
    public function __construct(
        private AgentCardData $card,
        private string $agentId = '',
    ) {
    }

    #[\Override]
    public function cardFor(string $agentId): AgentCardData
    {
        if ($this->agentId !== '' && $this->agentId !== $agentId) {
            throw A2aError::agentNotFound($agentId);
        }

        return $this->card;
    }
}
