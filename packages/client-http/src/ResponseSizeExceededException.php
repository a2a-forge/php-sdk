<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

use function sprintf;

/**
 * The response body exceeded the transport's configured size limit.
 *
 * Raised while the body is being consumed (chunked counting), before any
 * oversized body is handed to the caller. The message carries only the
 * limit and the observed byte count — never URLs, headers, or body content.
 */
final class ResponseSizeExceededException extends RuntimeException implements ClientExceptionInterface
{
    public function __construct(
        public readonly int $limitBytes,
        public readonly int $observedBytes,
    ) {
        parent::__construct(sprintf(
            'Response body exceeded the %d byte limit (at least %d bytes observed).',
            $limitBytes,
            $observedBytes,
        ));
    }
}
