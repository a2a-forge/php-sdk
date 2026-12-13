<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * OPTIONAL capability: extended Agent Card retrieval (E1/D12).
 * Absent until the server side supports extended cards (Track P).
 */
interface ExtendedCardClientInterface
{
    public function getExtendedAgentCard(string $agentId, string $version): AgentCardData;
}
