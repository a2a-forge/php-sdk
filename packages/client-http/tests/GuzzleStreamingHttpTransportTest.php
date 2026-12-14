<?php

declare(strict_types=1);

namespace A2aForge\Client\Http\Tests;

use A2aForge\Client\Http\GuzzleStreamingHttpTransport;
use A2aForge\Client\Http\SseParser;
use A2aForge\Client\Http\StreamTransportException;
use A2aForge\Client\Http\Tests\Support\LocalServer;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Request as Psr7Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

use function microtime;
use function str_contains;
use function strlen;

/**
 * Real-transport streaming tests against the loopback server:
 * chunks arrive incrementally (client-side timestamps), idle and
 * overall timeouts fire, and close() releases the connection.
 */
final class GuzzleStreamingHttpTransportTest extends TestCase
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

    private function transport(): GuzzleStreamingHttpTransport
    {
        $transport = GuzzleStreamingHttpTransport::wrap(new GuzzleClient());
        self::assertInstanceOf(GuzzleStreamingHttpTransport::class, $transport);

        return $transport;
    }

    private function url(string $path): string
    {
        return self::$server->baseUrl() . $path;
    }

    #[Test]
    public function chunksArriveIncrementallyBeforeStreamEnd(): void
    {
        $response = $this->transport()->sendStream(
            new Psr7Request('GET', $this->url('/sse-ticks?ms=300')),
            idleTimeoutSeconds: 5.0,
            overallTimeoutSeconds: 10.0,
        );

        self::assertSame(200, $response->statusCode());
        self::assertStringContainsString('text/event-stream', $response->headerLine('Content-Type'));

        $started    = microtime(true);
        $arrivals   = [];
        $parser     = new SseParser();
        $events     = [];
        foreach ($response->chunks() as $chunk) {
            $arrivals[] = microtime(true) - $started;
            foreach ($parser->feed($chunk) as $event) {
                $events[] = $event->data;
            }
        }
        $parser->finish();

        self::assertSame(['{"tick":1}', '{"tick":2}', '{"tick":3}'], $events);
        self::assertGreaterThanOrEqual(2, count($arrivals));
        // First chunk is in hand long before the paced stream ends:
        // the server sleeps 300ms between frames, three frames.
        self::assertLessThan(0.6, $arrivals[0]);
        self::assertGreaterThan(0.5, microtime(true) - $started);
    }

    #[Test]
    public function idleTimeoutFiresOnStalledStream(): void
    {
        $response = $this->transport()->sendStream(
            new Psr7Request('GET', $this->url('/sse-stall')),
            idleTimeoutSeconds: 0.3,
        );

        self::assertSame(200, $response->statusCode());
        $seen = '';

        try {
            foreach ($response->chunks() as $chunk) {
                $seen .= $chunk;
            }
            self::fail('expected a transport timeout exception');
        } catch (\Throwable $e) {
            self::assertStringContainsString('tick', $seen, 'first frame arrived before the stall');
            self::assertTrue(
                $e instanceof StreamTransportException,
                'expected StreamTransportException, got ' . $e::class . ': ' . $e->getMessage(),
            );
        }
    }

    #[Test]
    public function closeReleasesTheStreamAndStopsIteration(): void
    {
        $response = $this->transport()->sendStream(
            new Psr7Request('GET', $this->url('/sse-ticks?ms=2000')),
            idleTimeoutSeconds: 10.0,
        );

        $count = 0;
        foreach ($response->chunks() as $chunk) {
            $count++;
            $response->close();
            break;
        }

        self::assertSame(1, $count);
        self::assertTrue($response->isClosed());

        // Iterating a closed stream yields nothing further.
        $again = 0;
        foreach ($response->chunks() as $chunk) {
            $again++;
        }
        self::assertSame(0, $again);
    }

    #[Test]
    public function invalidTimeoutsAreRejected(): void
    {
        $transport = $this->transport();

        try {
            $transport->sendStream(new Psr7Request('GET', $this->url('/sse-ticks')), 0.0);
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $transport->sendStream(new Psr7Request('GET', $this->url('/sse-ticks')), 1.0, -1.0);
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    #[Test]
    public function nonHttpSchemeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->transport()->sendStream(new Psr7Request('GET', 'ftp://127.0.0.1/x'), 1.0);
    }

    #[Test]
    public function wrapReturnsNullForNonGuzzleClients(): void
    {
        $fake = new class implements ClientInterface {
            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                throw new \RuntimeException('unused');
            }
        };

        self::assertNull(GuzzleStreamingHttpTransport::wrap($fake));
    }

    #[Test]
    public function httpErrorStatusIsReturnedNotThrown(): void
    {
        $response = $this->transport()->sendStream(
            new Psr7Request('GET', $this->url('/status?code=404')),
            idleTimeoutSeconds: 5.0,
        );

        self::assertSame(404, $response->statusCode());
        $body = '';
        foreach ($response->chunks() as $chunk) {
            $body .= $chunk;
        }
        self::assertStringContainsString('status-body', $body);
        self::assertGreaterThan(0, strlen($body));
    }
}
