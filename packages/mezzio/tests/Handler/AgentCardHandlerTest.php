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
        self::assertSame('application/a2a+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('1.0', $response->getHeaderLine(A2aProtocol::HEADER_VERSION));

        $body = Requests::body($response);
        self::assertSame('Test Agent', $body['name']);
        self::assertArrayHasKey('supportedInterfaces', $body);
    }

    #[Test]
    public function rejectsNonGetMethods(): void
    {
        $response = $this->handler()->handle(Requests::rest('POST', A2aProtocol::AGENT_CARD_PATH));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('application/a2a+json', $response->getHeaderLine('Content-Type'));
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
