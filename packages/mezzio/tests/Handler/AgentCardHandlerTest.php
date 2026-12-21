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
    public function unknownAgentSurfacesAsAgentNotFound(): void
    {
        $response = $this->handler('another-agent')
            ->handle(Requests::rest('GET', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(404, $response->getStatusCode());

        $body = Requests::body($response);
        self::assertSame('AGENT_NOT_FOUND', $body['error']['details'][0]['reason']);
    }
}
