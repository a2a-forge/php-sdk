<?php

declare(strict_types=1);

namespace A2aForge\Client\Http\Tests;

use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Http\ResponseSizeExceededException;
use A2aForge\Client\Http\Tests\Support\LocalServer;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Throwable;

use function fclose;
use function microtime;
use function stream_socket_get_name;
use function stream_socket_server;
use function str_contains;
use function strlen;
use function strtolower;
use function substr;
use function strrpos;

/**
 * Real-transport tests against a controlled loopback server: timeouts
 * are enforced by curl through Guzzle's handler, sizes are enforced on
 * chunked and declared-length bodies, and failures stay distinguishable
 * (curl errno 28 = timeout, 7 = connection refused).
 */
final class LocalServerTransportTest extends TestCase
{
    private static ?LocalServer $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = new LocalServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    private function client(int $maxResponseBytes = GuzzleBoundedHttpClient::DEFAULT_MAX_RESPONSE_BYTES): GuzzleBoundedHttpClient
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(new GuzzleClient(), maxResponseBytes: $maxResponseBytes);
        assert($wrapped instanceof GuzzleBoundedHttpClient);

        return $wrapped;
    }

    private function url(string $path): string
    {
        return self::$server->baseUrl() . $path;
    }

    #[Test]
    public function requestWithinBudgetCompletes(): void
    {
        $start    = microtime(true);
        $response = $this->client()->sendBounded(new Psr7Request('GET', $this->url('/slow?ms=100')), 5.0);
        $elapsed  = microtime(true) - $start;

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('slow-ok', (string) $response->getBody());
        self::assertLessThan(2.0, $elapsed);
    }

    #[Test]
    public function requestExceedingBudgetTimesOutAsTransportFailure(): void
    {
        $start = microtime(true);

        try {
            $this->client()->sendBounded(new Psr7Request('GET', $this->url('/slow?ms=3000')), 0.3);
            self::fail('Expected a timeout transport failure.');
        } catch (Throwable $e) {
            $elapsed = microtime(true) - $start;

            self::assertInstanceOf(ClientExceptionInterface::class, $e);
            self::assertTrue(
                $e instanceof ConnectException && ($e->getHandlerContext()['errno'] ?? null) === 28
                || str_contains(strtolower($e->getMessage()), 'timed out'),
                'Failure must be identifiable as a timeout (curl errno 28 or message).',
            );
            self::assertLessThan(2.5, $elapsed, 'Timeout must fire near the budget, not after the server answers.');
            self::assertGreaterThanOrEqual(0.25, $elapsed);
        }
    }

    #[Test]
    public function budgetsAreIndependentPerRequest(): void
    {
        $client = $this->client();

        // First request exceeds its small budget…
        try {
            $client->sendBounded(new Psr7Request('GET', $this->url('/slow?ms=800')), 0.2);
            self::fail('Expected timeout on the first request.');
        } catch (ClientExceptionInterface) {
            // Expected: per-request budget, polling/composition is the caller's policy.
        }

        // …the next request gets its own fresh budget and succeeds.
        $response = $client->sendBounded(new Psr7Request('GET', $this->url('/echo')), 5.0);
        self::assertSame('echo-ok', (string) $response->getBody());
    }

    #[Test]
    public function connectionRefusedIsDistinguishableFromTimeout(): void
    {
        // Bind then release a port so nothing listens there.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        assert($socket !== false);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        try {
            $this->client()->sendBounded(new Psr7Request('GET', 'http://127.0.0.1:' . $port . '/echo'), 5.0);
            self::fail('Expected a connection failure.');
        } catch (ConnectException $e) {
            $errno = $e->getHandlerContext()['errno'] ?? null;
            self::assertNotSame(28, $errno, 'Connection refused (errno 7) must not look like a timeout (errno 28).');
            self::assertSame(7, $errno);
        }
    }

    #[Test]
    public function declaredLengthBodyBelowLimitIsReturnedIntact(): void
    {
        $response = $this->client(maxResponseBytes: 10000)
            ->sendBounded(new Psr7Request('GET', $this->url('/big?bytes=5000')), 5.0);

        self::assertSame(5000, strlen((string) $response->getBody()));
    }

    #[Test]
    public function bodyAboveLimitIsRejected(): void
    {
        $this->expectException(ResponseSizeExceededException::class);

        $this->client(maxResponseBytes: 10000)
            ->sendBounded(new Psr7Request('GET', $this->url('/big?bytes=50000')), 5.0);
    }

    #[Test]
    public function chunkedBodyAboveLimitIsRejectedWhileConsuming(): void
    {
        try {
            $this->client(maxResponseBytes: 10000)
                ->sendBounded(new Psr7Request('GET', $this->url('/chunked?bytes=50000')), 5.0);
            self::fail('Expected ResponseSizeExceededException for the chunked body.');
        } catch (ResponseSizeExceededException $e) {
            self::assertSame(10000, $e->limitBytes);
            self::assertGreaterThan(10000, $e->observedBytes);
        }
    }

    #[Test]
    public function chunkedBodyBelowLimitIsReturnedIntact(): void
    {
        $response = $this->client(maxResponseBytes: 10000)
            ->sendBounded(new Psr7Request('GET', $this->url('/chunked?bytes=5000')), 5.0);

        self::assertSame(5000, strlen((string) $response->getBody()));
    }

    #[Test]
    public function redirectResponseIsReturnedWhenRedirectsDisabled(): void
    {
        $response = $this->client()->sendBounded(new Psr7Request('GET', $this->url('/redirect')), 5.0);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/echo', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function httpErrorStatusIsReturnedOverRealTransport(): void
    {
        $response = $this->client()->sendBounded(new Psr7Request('GET', $this->url('/status?code=500')), 5.0);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('status-body', (string) $response->getBody());
    }
}
