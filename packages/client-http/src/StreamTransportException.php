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
 *
 * Carries a stable machine-readable {@see $category} so callers can
 * distinguish overall-deadline expiry from idle/read timeout and
 * connection failure without relying on exception message text.
 */
final class StreamTransportException extends RuntimeException implements ClientExceptionInterface
{
    public const CATEGORY_OVERALL_DEADLINE = 'overall_deadline';
    public const CATEGORY_IDLE_READ        = 'idle_read';
    public const CATEGORY_CONNECTION       = 'connection';

    public readonly string $category;

    public function __construct(
        string $message = '',
        string $category = self::CATEGORY_CONNECTION,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->category = $category;
    }
}
