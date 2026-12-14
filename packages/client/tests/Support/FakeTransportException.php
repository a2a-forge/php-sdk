<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests\Support;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

/**
 * Transport failure double whose message mimics curl/Guzzle timeout and
 * connection wording, so the client's category heuristic is exercised
 * exactly as it would be against a real transport.
 */
final class FakeTransportException extends RuntimeException implements ClientExceptionInterface
{
    public static function timedOut(): self
    {
        return new self('cURL error 28: Operation timed out after 330000 milliseconds');
    }

    public static function connectionRefused(): self
    {
        return new self('cURL error 7: Failed to connect to 127.0.0.1 port 9: Connection refused');
    }
}
