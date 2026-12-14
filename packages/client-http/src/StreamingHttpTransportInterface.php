<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;

/**
 * OPTIONAL transport capability: send a request and stream the
 * response body incrementally instead of materialising it.
 * Distinct from {@see BoundedHttpClientInterface}, whose contract
 * is a complete bounded body; streaming callers feature-detect
 * this interface and must not repurpose the bounded transport.
 *
 * Timeouts: `$idleTimeoutSeconds` bounds the gap between body
 * chunks (a read that stalls longer fails); `$overallTimeoutSeconds`,
 * when given, additionally bounds the whole stream from send to
 * completion. Both must be finite and greater than zero. HTTP
 * error statuses are returned as the (streamed) response, not
 * thrown — receiving a response and failing to obtain one stay
 * distinguishable. Transport failures throw
 * {@see ClientExceptionInterface}.
 */
interface StreamingHttpTransportInterface
{
    /**
     * @throws ClientExceptionInterface
     */
    public function sendStream(
        RequestInterface $request,
        float $idleTimeoutSeconds,
        ?float $overallTimeoutSeconds = null,
    ): StreamedHttpResponse;
}
