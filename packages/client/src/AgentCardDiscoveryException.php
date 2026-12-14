<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use RuntimeException;
use Throwable;

/**
 * Raised when Agent Card discovery cannot produce a validated card:
 * transport failure, non-success HTTP status, malformed JSON, or a card
 * missing its required fields. The previous exception (when the failure
 * came from the transport) is preserved; messages never embed request
 * credentials or bodies. Discovery never falls back to a fabricated card.
 */
final class AgentCardDiscoveryException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
