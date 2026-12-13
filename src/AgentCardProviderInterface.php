<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\A2aError;

/**
 * Smallest card-discovery need of CORE (E1, D9): one card per agent id.
 * CORE never depends on a host agent registry.
 */
interface AgentCardProviderInterface
{
    /**
     * @throws A2aError When no card exists for the agent id.
     */
    public function cardFor(string $agentId): AgentCardData;
}
