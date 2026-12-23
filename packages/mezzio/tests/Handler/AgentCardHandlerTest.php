<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Handler;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\AgentCardData;
use A2aForge\Core\StaticAgentCardProvider;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Handler\AgentCardHandler;
use A2aForge\Mezzio\Tests\Support\Requests;
use A2aForge\Mezzio\VersionNegotiator;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AgentCardHandlerTest extends TestCase
{
    private function handler(string $providerAgentId = 'test-agent'): AgentCardHandler
    {
        $card = new AgentCardData(
            'Test Agent',
            'A scripted test agent.',
            supportedInterfaces: [
                [
                    'url'             => 'https://forge.test/a2a',
                    'protocolBinding' => A2aProtocol::BINDING_HTTP_JSON,
                    'protocolVersion' => A2aProtocol::VERSION,
                ],
            ],
        );

        return new AgentCardHandler(
            new StaticAgentCardProvider($card, $providerAgentId),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
            'test-agent',
        );
    }

    #[Test]
    public function servesTheCardWithProtocolHeaders(): void
    {
        $response = $this->handler()->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(A2aProtocol::MEDIA_TYPE, $response->getHeaderLine('Content-Type'));
        self::assertSame('1.0', $response->getHeaderLine(A2aProtocol::HEADER_VERSION));

        $body = Requests::body($response);
        self::assertSame('Test Agent', $body['name']);
        self::assertArrayHasKey('supportedInterfaces', $body);
    }

    #[Test]
    public function discoversCardWithoutVersionHeader(): void
    {
        // Spec 8.2: discovery precedes protocol interaction; a client may not
        // yet know which A2A-Version to send, so discovery without a version is
        // served without version negotiation.
        $request = Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH)
            ->withoutHeader(A2aProtocol::HEADER_VERSION);

        self::assertFalse($request->hasHeader(A2aProtocol::HEADER_VERSION));

        $response = $this->handler()->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(A2aProtocol::MEDIA_TYPE, $response->getHeaderLine('Content-Type'));
        self::assertSame('1.0', $response->getHeaderLine(A2aProtocol::HEADER_VERSION));

        $body = Requests::body($response);
        self::assertSame('Test Agent', $body['name']);
        self::assertArrayHasKey('supportedInterfaces', $body);
    }

    #[Test]
    public function rejectsUnsupportedVersionOnDiscovery(): void
    {
        // Discovery does not require a version, but an explicitly supplied
        // unsupported version is still rejected per spec 3.6.2.
        $response = $this->handler()->handle(
            Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH, '', A2aProtocol::MEDIA_TYPE, '0.3'),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(A2aProtocol::MEDIA_TYPE, $response->getHeaderLine('Content-Type'));

        $body = Requests::body($response);
        self::assertSame('VERSION_NOT_SUPPORTED', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function rejectsNonGetMethods(): void
    {
        $response = $this->handler()->handle(Requests::rest('POST', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame(A2aProtocol::MEDIA_TYPE, $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function agentCardResponseIncludesCacheControlHeader(): void
    {
        // Spec 8.6.1 (CARD-CACHE-001): Agent Card HTTP endpoints SHOULD
        // include a Cache-Control response header with a max-age directive.
        $response = $this->handler()->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(200, $response->getStatusCode());
        $cacheControl = $response->getHeaderLine('Cache-Control');
        self::assertNotSame('', $cacheControl);
        self::assertStringContainsString('max-age', strtolower($cacheControl));
    }

    #[Test]
    public function agentCardResponseIncludesETagHeader(): void
    {
        // Spec 8.6.1 (CARD-CACHE-002): Agent Card HTTP endpoints SHOULD
        // include an ETag response header derived from the card content.
        $response = $this->handler()->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(200, $response->getStatusCode());
        $etag = $response->getHeaderLine('ETag');
        self::assertNotSame('', $etag);
        self::assertStringStartsWith('"', $etag);
        self::assertStringEndsWith('"', $etag);
    }

    #[Test]
    public function identicalCardsProduceStableETags(): void
    {
        $response1 = $this->handler()->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH));
        $response2 = $this->handler()->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(
            $response1->getHeaderLine('ETag'),
            $response2->getHeaderLine('ETag'),
            'Identical Agent Cards must produce identical ETags.',
        );
    }

    #[Test]
    public function agentCardETagChangesWhenCardChanges(): void
    {
        $card1 = new AgentCardData('Agent A', 'Description A');
        $card2 = new AgentCardData('Agent B', 'Description B');

        $handler1 = new AgentCardHandler(
            new StaticAgentCardProvider($card1, 'test-agent'),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
            'test-agent',
        );
        $handler2 = new AgentCardHandler(
            new StaticAgentCardProvider($card2, 'test-agent'),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
            'test-agent',
        );

        $etag1 = $handler1->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH))->getHeaderLine('ETag');
        $etag2 = $handler2->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH))->getHeaderLine('ETag');

        self::assertNotSame($etag1, $etag2, 'Different Agent Cards must produce different ETags.');
    }

    #[Test]
    public function errorResponsesDoNotIncludeCachingHeaders(): void
    {
        // Error responses (e.g., agent not found) should not carry
        // caching headers intended for successful Agent Card responses.
        $response = $this->handler('another-agent')
            ->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Cache-Control'));
        self::assertSame('', $response->getHeaderLine('ETag'));

        $body = Requests::body($response);
        self::assertSame('AGENT_NOT_FOUND', $body['error']['details'][0]['reason']);
    }
}
