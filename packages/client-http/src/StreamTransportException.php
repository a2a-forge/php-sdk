<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use RuntimeException;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * Streaming transport failure (timeout expiry, connection loss
 * mid-stream, use after close). Implements PSR-18's
 * {@see ClientExceptionInterface} so existing transport-failure
 * classification in protocol clients applies unchanged.
 */
final class StreamTransportException extends RuntimeException implements ClientExceptionInterface
{
}
