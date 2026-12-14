<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use LogicException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

use function is_finite;
use function microtime;
use function min;
use function sprintf;
use function strtolower;

/**
 * Streaming transport over a Guzzle client: the response body is
 * returned as a live stream (`'stream' => true`) so chunks reach
 * the caller as they arrive instead of after full download — the
 * bounded transport's copy loop is never involved.
 *
 * - Idle timeout maps to Guzzle's `read_timeout` (bounds each
 *   blocking read); the overall timeout maps to `timeout` plus a
 *   deadline checked between chunk reads in
 *   {@see StreamedHttpResponse}. `connect_timeout` is capped at 5s.
 * - Redirects are never followed for streams (a 3xx is returned
 *   as the streamed response): silently re-issuing a streaming
 *   POST after a redirect would corrupt the operation.
 * - Only http(s) URIs; TLS verification stays the wrapped
 *   client's configuration. HTTP errors return as responses.
 */
final readonly class GuzzleStreamingHttpTransport implements StreamingHttpTransportInterface
{
    private const CONNECT_TIMEOUT_CAP_SECONDS = 5.0;

    public function __construct(
        private ClientInterface $client,
    ) {
    }

    /**
     * Wrap a client iff it is Guzzle-backed and can stream.
     * Direct construction with a non-Guzzle client fails explicitly
     * in {@see sendStream()} rather than silently buffering.
     */
    public static function wrap(ClientInterface $client): ?StreamingHttpTransportInterface
    {
        return $client instanceof GuzzleClientInterface ? new self($client) : null;
    }

    #[Override]
    public function sendStream(RequestInterface $request, float $idleTimeoutSeconds, ?float $overallTimeoutSeconds = null): StreamedHttpResponse
    {
        self::assertValidTimeout($idleTimeoutSeconds, 'Idle timeout');
        if ($overallTimeoutSeconds !== null) {
            self::assertValidTimeout($overallTimeoutSeconds, 'Overall timeout');
        }

        self::assertHttpScheme($request);

        if (! $this->client instanceof GuzzleClientInterface) {
            throw new LogicException(
                'GuzzleStreamingHttpTransport requires a Guzzle-backed HTTP client; '
                . 'use GuzzleStreamingHttpTransport::wrap() to feature-detect support.',
            );
        }

        $started  = microtime(true);
        $response = $this->client->send($request, [
            RequestOptions::STREAM          => true,
            RequestOptions::HTTP_ERRORS     => false,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::READ_TIMEOUT    => $idleTimeoutSeconds,
            RequestOptions::TIMEOUT         => $overallTimeoutSeconds ?? 0.0,
            RequestOptions::CONNECT_TIMEOUT => min($idleTimeoutSeconds, self::CONNECT_TIMEOUT_CAP_SECONDS),
        ]);

        $deadline = $overallTimeoutSeconds !== null ? $started + $overallTimeoutSeconds : null;

        return new StreamedHttpResponse($response, $deadline);
    }

    private static function assertValidTimeout(float $timeoutSeconds, string $label): void
    {
        if (! is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException(
                $label . ' must be a finite number of seconds greater than zero.',
            );
        }
    }

    private static function assertHttpScheme(RequestInterface $request): void
    {
        $scheme = strtolower($request->getUri()->getScheme());

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException(sprintf(
                'Only http(s) requests are supported; got scheme "%s".',
                $scheme === '' ? '(none)' : $scheme,
            ));
        }
    }
}
