<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * OPTIONAL transport capability: the HTTP client can enforce a
 * per-request timeout budget. PSR-18 itself has no timeout standard, so a
 * plain {@see ClientInterface} must never be assumed bounded — callers
 * feature-detect with instanceof and only claim enforced timeouts when this
 * capability is present.
 *
 * This contract lives in the transport package, not in CORE: CORE stays
 * free of PSR types, and the capability is a property of an HTTP
 * implementation, not of the protocol. Higher-level clients (such as a
 * host's protocol client implementing CORE's `A2aClientInterface`)
 * consume it via feature detection.
 *
 * The budget is per HTTP request. It is not a total budget for a
 * multi-request operation (such as submit-then-poll): callers compose
 * per-request budgets into their own operation-level policy.
 */
interface BoundedHttpClientInterface extends ClientInterface
{
    /**
     * Send under an explicit timeout budget (seconds).
     *
     * The timeout must be finite and greater than zero. Implementations
     * throw the transport's usual client exception on expiry; they must
     * distinguish timeout from connection failure where the transport can.
     * An HTTP error response (4xx/5xx) is returned as a response, not
     * thrown: receiving a response and failing to obtain one are distinct
     * outcomes for callers.
     */
    public function sendBounded(RequestInterface $request, float $timeoutSeconds): ResponseInterface;
}
