<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use LogicException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

use function is_finite;
use function is_numeric;
use function min;
use function sprintf;
use function strlen;
use function strtolower;

/**
 * Bounded transport adapter: gives a Guzzle client the
 * {@see BoundedHttpClientInterface} capability by using Guzzle's per-request
 * timeout options, and enforces the package's transport guarantees on every
 * send:
 *
 * - Per-request timeout is validated (finite, > 0) and applied as
 *   `connect_timeout` capped at 5s plus overall `timeout`. Zero would mean
 *   "no timeout" to curl, so it is rejected instead of silently unbounded.
 * - Response bodies are size-bounded while being consumed: a declared
 *   `Content-Length` over the limit fails immediately, and the actual body
 *   is copied through in chunks with a running byte count — never cast to
 *   string unbounded. Oversize raises {@see ResponseSizeExceededException}
 *   before a bounded body is returned. (During the transfer itself,
 *   Guzzle/curl buffers to a temporary stream; the guarantee enforced here
 *   is that this package never hands an over-limit body to its caller and
 *   never buffers an unbounded body in memory.)
 * - Redirects are explicit policy, never inherited silently: disabled by
 *   default (3xx responses are returned as-is), or followed up to a fixed
 *   maximum over http(s) only when the host opts in. {@see $allowRedirects}
 * - HTTP error statuses are returned as responses (`http_errors` off):
 *   a received response and a transport failure stay distinguishable.
 *   Transport failures propagate as Guzzle's PSR-18 client exceptions
 *   unchanged, with the original exception intact.
 * - Only http(s) request URIs are sent; other schemes fail explicitly.
 *   TLS verification is never weakened here — it stays the wrapped
 *   client's configuration (Guzzle's default is verification on).
 *
 * {@see wrap()} returns null for clients that are not Guzzle-backed
 * (callers must then not claim boundedness). Direct construction with a
 * non-Guzzle client fails explicitly in {@see sendBounded()} instead of
 * silently sending unbounded (F-09). Plain PSR-18 {@see sendRequest()}
 * applies the same size/scheme policy but cannot enforce a timeout —
 * no budget parameter exists on that method — so timeout claims belong
 * only to {@see sendBounded()}.
 */
final readonly class GuzzleBoundedHttpClient implements BoundedHttpClientInterface
{
    public const DEFAULT_MAX_RESPONSE_BYTES = 10485760;
    public const DEFAULT_MAX_REDIRECTS      = 5;

    private const CONNECT_TIMEOUT_CAP_SECONDS = 5.0;
    private const READ_CHUNK_BYTES            = 8192;

    /**
     * @throws InvalidArgumentException When $maxResponseBytes is not positive.
     */
    public function __construct(
        private ClientInterface $client,
        private int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        private bool $allowRedirects = false,
    ) {
        if ($this->maxResponseBytes < 1) {
            throw new InvalidArgumentException('Maximum response size must be a positive number of bytes.');
        }
    }

    /**
     * Wrap a client iff it is Guzzle-backed and can enforce timeouts.
     */
    public static function wrap(
        ClientInterface $client,
        int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        bool $allowRedirects = false,
    ): ?BoundedHttpClientInterface {
        return $client instanceof GuzzleClientInterface
            ? new self($client, $maxResponseBytes, $allowRedirects)
            : null;
    }

    /**
     * @throws ClientExceptionInterface
     * @throws InvalidArgumentException When the timeout or request URI is invalid.
     * @throws ResponseSizeExceededException When the response body exceeds the limit.
     */
    #[Override]
    public function sendBounded(RequestInterface $request, float $timeoutSeconds): ResponseInterface
    {
        self::assertValidTimeout($timeoutSeconds);
        self::assertHttpScheme($request);

        if (! $this->client instanceof GuzzleClientInterface) {
            // F-09: a directly-constructed non-Guzzle client cannot enforce the
            // budget. Claiming BoundedHttpClientInterface while sending
            // unbounded would silently break the timeout guarantee — reject
            // explicitly instead. (wrap() never produces this state.)
            throw new LogicException(
                'GuzzleBoundedHttpClient requires a Guzzle-backed HTTP client; '
                . 'use GuzzleBoundedHttpClient::wrap() to feature-detect support.',
            );
        }

        $response = $this->client->send($request, [
            RequestOptions::TIMEOUT         => $timeoutSeconds,
            RequestOptions::CONNECT_TIMEOUT => min($timeoutSeconds, self::CONNECT_TIMEOUT_CAP_SECONDS),
            RequestOptions::HTTP_ERRORS     => false,
            RequestOptions::ALLOW_REDIRECTS => $this->redirectPolicy(),
        ]);

        return $this->bounded($response);
    }

    /**
     * PSR-18 send. Applies the scheme and response-size policy; a timeout
     * cannot be enforced here (PSR-18 carries no budget), which is exactly
     * why callers that need one feature-detect {@see BoundedHttpClientInterface}.
     *
     * @throws ClientExceptionInterface
     * @throws InvalidArgumentException When the request URI is invalid.
     * @throws ResponseSizeExceededException When the response body exceeds the limit.
     */
    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        self::assertHttpScheme($request);

        if ($this->client instanceof GuzzleClientInterface) {
            $response = $this->client->send($request, [
                RequestOptions::HTTP_ERRORS     => false,
                RequestOptions::ALLOW_REDIRECTS => $this->redirectPolicy(),
            ]);
        } else {
            $response = $this->client->sendRequest($request);
        }

        return $this->bounded($response);
    }

    /**
     * Enforces the size limit before the caller sees the body: declared
     * length first (no body read), then chunked counting while copying
     * into a fresh bounded buffer.
     *
     * @throws ResponseSizeExceededException
     */
    private function bounded(ResponseInterface $response): ResponseInterface
    {
        $declared = $response->getHeaderLine('Content-Length');

        if (is_numeric($declared) && (int) $declared > $this->maxResponseBytes) {
            throw new ResponseSizeExceededException($this->maxResponseBytes, (int) $declared);
        }

        $body     = $response->getBody();
        $buffer   = '';
        $observed = 0;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        while (! $body->eof()) {
            $chunk = $body->read(self::READ_CHUNK_BYTES);

            if ($chunk === '') {
                break;
            }

            $observed += strlen($chunk);

            if ($observed > $this->maxResponseBytes) {
                throw new ResponseSizeExceededException($this->maxResponseBytes, $observed);
            }

            $buffer .= $chunk;
        }

        return $response->withBody(Utils::streamFor($buffer));
    }

    /**
     * @return bool|array<string, mixed>
     */
    private function redirectPolicy(): bool|array
    {
        if (! $this->allowRedirects) {
            return false;
        }

        return [
            'max'       => self::DEFAULT_MAX_REDIRECTS,
            'protocols' => ['http', 'https'],
            'strict'    => true,
        ];
    }

    private static function assertValidTimeout(float $timeoutSeconds): void
    {
        if (! is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException(
                'Timeout must be a finite number of seconds greater than zero.',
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
