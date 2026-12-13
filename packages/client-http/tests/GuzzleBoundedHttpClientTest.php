<?php

declare(strict_types=1);

namespace A2aForge\Client\Http\Tests;

use A2aForge\Client\Http\BoundedHttpClientInterface;
use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Http\ResponseSizeExceededException;
use A2aForge\Client\Http\Tests\Support\FakePsr18Client;
use A2aForge\Core\A2aClientInterface;
use A2aForge\Core\ExtendedCardClientInterface;
use A2aForge\Core\StreamingA2aClientInterface;
use A2aForge\Core\TaskListClientInterface;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

use function file_get_contents;
use function fopen;
use function fwrite;
use function str_repeat;
use function strlen;

final class GuzzleBoundedHttpClientTest extends TestCase
{
    private static function guzzle(MockHandler $mock): GuzzleClient
    {
        return new GuzzleClient(['handler' => HandlerStack::create($mock)]);
    }

    private static function request(string $url = 'https://example.test/echo'): Psr7Request
    {
        return new Psr7Request('GET', $url);
    }

    #[Test]
    public function wrapRejectsNonGuzzleClients(): void
    {
        self::assertNull(GuzzleBoundedHttpClient::wrap(new FakePsr18Client([])));
    }

    #[Test]
    public function wrapAcceptsGuzzleAndSatisfiesOnlyTheTransportContract(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler()));

        self::assertInstanceOf(BoundedHttpClientInterface::class, $wrapped);
        self::assertInstanceOf(ClientInterface::class, $wrapped);

        // Higher-level protocol capabilities stay separate: the transport
        // implements none of CORE's client interfaces.
        self::assertNotInstanceOf(A2aClientInterface::class, $wrapped);
        self::assertNotInstanceOf(StreamingA2aClientInterface::class, $wrapped);
        self::assertNotInstanceOf(TaskListClientInterface::class, $wrapped);
        self::assertNotInstanceOf(ExtendedCardClientInterface::class, $wrapped);
    }

    #[Test]
    public function sendBoundedRejectsNonGuzzleClientExplicitly(): void
    {
        // Direct construction bypasses wrap(); bounded sending must fail
        // explicitly rather than silently sending unbounded (F-09).
        $wrapped = new GuzzleBoundedHttpClient(new FakePsr18Client([new Response(200, [], 'ok')]));

        $this->expectException(LogicException::class);
        $wrapped->sendBounded(self::request(), 2.5);
    }

    #[Test]
    public function sendBoundedReturnsTheResponseBody(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([
            new Response(200, [], 'bounded-ok'),
        ])));
        assert($wrapped !== null);

        $response = $wrapped->sendBounded(self::request(), 2.5);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('bounded-ok', (string) $response->getBody());
    }

    #[Test]
    public function sequentialRequestsCarryIndependentTimeouts(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([
            new Response(200, [], 'first'),
            new Response(200, [], 'second'),
        ])));
        assert($wrapped !== null);

        self::assertSame('first', (string) $wrapped->sendBounded(self::request(), 2.5)->getBody());
        self::assertSame('second', (string) $wrapped->sendBounded(self::request(), 0.25)->getBody());
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidTimeoutProvider(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.5];
        yield 'infinite' => [INF];
        yield 'nan' => [NAN];
    }

    #[Test]
    #[DataProvider('invalidTimeoutProvider')]
    public function invalidTimeoutsAreRejectedBeforeSending(float $timeout): void
    {
        // Empty mock queue: any actual send attempt would fail differently.
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([])));
        assert($wrapped !== null);

        $this->expectException(InvalidArgumentException::class);
        $wrapped->sendBounded(self::request(), $timeout);
    }

    #[Test]
    public function nonPositiveResponseLimitIsRejectedAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new GuzzleBoundedHttpClient(new FakePsr18Client([]), 0);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonHttpSchemeProvider(): iterable
    {
        yield 'ftp' => ['ftp://example.test/file'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'relative (no scheme)' => ['/just/a/path'];
    }

    #[Test]
    #[DataProvider('nonHttpSchemeProvider')]
    public function nonHttpSchemesAreRejected(string $url): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([])));
        assert($wrapped !== null);

        $this->expectException(InvalidArgumentException::class);
        $wrapped->sendBounded(self::request($url), 2.5);
    }

    #[Test]
    public function httpErrorStatusesAreReturnedNotThrown(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([
            new Response(500, [], 'server-error-body'),
            new Response(404, [], 'missing'),
        ])));
        assert($wrapped !== null);

        $error = $wrapped->sendBounded(self::request(), 2.5);
        self::assertSame(500, $error->getStatusCode());
        self::assertSame('server-error-body', (string) $error->getBody());

        self::assertSame(404, $wrapped->sendBounded(self::request(), 2.5)->getStatusCode());
    }

    #[Test]
    public function transportFailuresPropagateUnwrapped(): void
    {
        $failure = new ConnectException('cURL error 7: couldn\'t connect', self::request());
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([$failure])));
        assert($wrapped !== null);

        try {
            $wrapped->sendBounded(self::request(), 2.5);
            self::fail('Expected the transport exception to propagate.');
        } catch (ConnectException $e) {
            // Same instance, not a wrapped copy: callers can inspect the
            // curl handler context (errno 28 = timeout, 7 = refused, …).
            self::assertSame($failure, $e);
            self::assertInstanceOf(ClientExceptionInterface::class, $e);
        }
    }

    #[Test]
    public function responseBelowLimitPasses(): void
    {
        $body    = str_repeat('x', 9999);
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([new Response(200, [], $body)])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        self::assertSame($body, (string) $wrapped->sendBounded(self::request(), 2.5)->getBody());
    }

    #[Test]
    public function responseExactlyAtLimitPasses(): void
    {
        $body    = str_repeat('x', 10000);
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([new Response(200, [], $body)])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        self::assertSame(10000, strlen((string) $wrapped->sendBounded(self::request(), 2.5)->getBody()));
    }

    #[Test]
    public function responseAboveLimitIsRejectedWhileBeingConsumed(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([new Response(200, [], str_repeat('x', 10001))])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        try {
            $wrapped->sendBounded(self::request(), 2.5);
            self::fail('Expected ResponseSizeExceededException.');
        } catch (ResponseSizeExceededException $e) {
            self::assertSame(10000, $e->limitBytes);
            self::assertGreaterThan(10000, $e->observedBytes);
            self::assertInstanceOf(ClientExceptionInterface::class, $e);
        }
    }

    #[Test]
    public function declaredContentLengthOverLimitFailsWithoutTrustingTheBody(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([
                new Response(200, ['Content-Length' => '20000'], 'short'),
            ])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        $this->expectException(ResponseSizeExceededException::class);
        $wrapped->sendBounded(self::request(), 2.5);
    }

    #[Test]
    public function lyingContentLengthDoesNotBypassCounting(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([
                new Response(200, ['Content-Length' => '5'], str_repeat('x', 20000)),
            ])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        $this->expectException(ResponseSizeExceededException::class);
        $wrapped->sendBounded(self::request(), 2.5);
    }

    #[Test]
    public function nonSeekableBodiesAreCountedWhileConsumed(): void
    {
        $stream  = new NoSeekStream(Utils::streamFor(str_repeat('y', 20000)));
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([new Response(200, [], $stream)])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        $this->expectException(ResponseSizeExceededException::class);
        $wrapped->sendBounded(self::request(), 2.5);
    }

    #[Test]
    public function emptyBodyPasses(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([
            new Response(204),
        ])));
        assert($wrapped !== null);

        self::assertSame('', (string) $wrapped->sendBounded(self::request(), 2.5)->getBody());
    }

    #[Test]
    public function sizeLimitAppliesToErrorResponseBodiesToo(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([
                new Response(500, [], str_repeat('e', 20000)),
            ])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        $this->expectException(ResponseSizeExceededException::class);
        $wrapped->sendBounded(self::request(), 2.5);
    }

    #[Test]
    public function redirectsAreNotFollowedByDefault(): void
    {
        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([
            new Response(302, ['Location' => 'https://example.test/echo']),
        ])));
        assert($wrapped !== null);

        $response = $wrapped->sendBounded(self::request(), 2.5);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('https://example.test/echo', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function redirectsAreFollowedWhenExplicitlyEnabled(): void
    {
        $history = [];
        $stack   = HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => 'https://example.test/final']),
            new Response(200, [], 'final-body'),
        ]));
        $stack->push(Middleware::history($history));

        $wrapped = GuzzleBoundedHttpClient::wrap(
            new GuzzleClient(['handler' => $stack]),
            allowRedirects: true,
        );
        assert($wrapped !== null);

        $response = $wrapped->sendBounded(self::request(), 2.5);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('final-body', (string) $response->getBody());
        self::assertCount(2, $history);
        self::assertSame('https://example.test/final', (string) $history[1]['request']->getUri());
    }

    #[Test]
    public function redirectLoopsFailExplicitly(): void
    {
        $queue = [];
        for ($i = 0; $i < 8; $i++) {
            $queue[] = new Response(302, ['Location' => 'https://example.test/loop']);
        }

        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler($queue)),
            allowRedirects: true,
        );
        assert($wrapped !== null);

        $this->expectException(TooManyRedirectsException::class);
        $wrapped->sendBounded(self::request('https://example.test/loop'), 2.5);
    }

    #[Test]
    public function authorizationIsNotForwardedAcrossCrossOriginRedirects(): void
    {
        $history = [];
        $stack   = HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => 'https://other.test/final']),
            new Response(200, [], 'ok'),
        ]));
        $stack->push(Middleware::history($history));

        $wrapped = GuzzleBoundedHttpClient::wrap(
            new GuzzleClient(['handler' => $stack]),
            allowRedirects: true,
        );
        assert($wrapped !== null);

        $request = self::request()->withHeader('Authorization', 'Bearer secret-token');
        $wrapped->sendBounded($request, 2.5);

        self::assertCount(2, $history);
        self::assertSame('Bearer secret-token', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertSame('', $history[1]['request']->getHeaderLine('Authorization'));
    }

    #[Test]
    public function credentialsInUrlAreAllowedButNeverLeakIntoOurExceptions(): void
    {
        // Existing policy: userinfo in the request URI is the caller's
        // business (the wrapped client handles it); this package simply
        // never echoes URLs or credentials into its own messages.
        $wrapped = GuzzleBoundedHttpClient::wrap(
            self::guzzle(new MockHandler([
                new Response(200, [], str_repeat('x', 20000)),
            ])),
            maxResponseBytes: 10000,
        );
        assert($wrapped !== null);

        try {
            $wrapped->sendBounded(self::request('https://user:s3cr3tpass@example.test/echo'), 2.5);
            self::fail('Expected ResponseSizeExceededException.');
        } catch (ResponseSizeExceededException $e) {
            self::assertStringNotContainsString('s3cr3tpass', $e->getMessage());
            self::assertStringNotContainsString('example.test', $e->getMessage());
        }
    }

    #[Test]
    public function plainSendRequestAppliesSchemeAndSizePolicy(): void
    {
        $wrapped = new GuzzleBoundedHttpClient(new FakePsr18Client([
            new Response(200, [], str_repeat('x', 20000)),
        ]), maxResponseBytes: 10000);

        $this->expectException(ResponseSizeExceededException::class);
        $wrapped->sendRequest(self::request());
    }

    #[Test]
    public function plainSendRequestRejectsNonHttpSchemes(): void
    {
        $wrapped = new GuzzleBoundedHttpClient(new FakePsr18Client([]));

        $this->expectException(InvalidArgumentException::class);
        $wrapped->sendRequest(self::request('ftp://example.test/file'));
    }

    #[Test]
    public function tlsVerificationIsNeverDisabledByThisPackage(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../src/GuzzleBoundedHttpClient.php');

        // The wrapped Guzzle client owns TLS configuration (verified by
        // default); the transport must never pass an insecure override.
        self::assertStringNotContainsString('VERIFY', $source);
        self::assertStringNotContainsString("'verify'", $source);
    }

    #[Test]
    public function consumedBodyIsIndependentOfTheOriginalStream(): void
    {
        $temp = fopen('php://temp', 'r+');
        assert($temp !== false);
        fwrite($temp, 'replayable-body');

        $wrapped = GuzzleBoundedHttpClient::wrap(self::guzzle(new MockHandler([
            new Response(200, [], Utils::streamFor($temp)),
        ])));
        assert($wrapped !== null);

        $response = $wrapped->sendBounded(self::request(), 2.5);

        // The returned body was fully consumed and replaced by a bounded
        // copy the caller can read and rewind.
        self::assertSame('replayable-body', (string) $response->getBody());
        $response->getBody()->rewind();
        self::assertSame('replayable-body', (string) $response->getBody());
    }
}
