<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests;

use A2aForge\Client\Protocol\AgentCardDiscovery;
use A2aForge\Client\Protocol\AgentCardDiscoveryException;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\Tests\Support\FakeBoundedClient;
use A2aForge\Client\Protocol\Tests\Support\FakeTransportException;
use A2aForge\Client\Protocol\Tests\Support\Responses;
use Laminas\Diactoros\RequestFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

final class AgentCardDiscoveryTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private static function config(array $overrides = []): ClientConfig
    {
        return ClientConfig::fromArray(array_merge([
            'endpoint' => 'http://127.0.0.1:8080/a2a',
            'transport_timeout_seconds' => 42,
        ], $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private static function cardArray(): array
    {
        return [
            'name' => 'researcher',
            'description' => 'Research agent',
            'supportedInterfaces' => [[
                'url' => 'http://127.0.0.1:8080/a2a',
                'protocolBinding' => 'JSONRPC',
                'protocolVersion' => '1.0',
            ]],
            'version' => '2.3.4',
            'capabilities' => ['streaming' => true, 'pushNotifications' => false, 'extendedAgentCard' => false],
            'defaultInputModes' => ['text/plain'],
            'defaultOutputModes' => ['text/plain', 'application/json'],
            'skills' => [[
                'id' => 'research',
                'name' => 'Research',
                'description' => 'Looks things up',
                'examples' => ['what is fragmentation?'],
                'tags' => ['search'],
                'inputModes' => ['text/plain'],
                'outputModes' => ['text/plain'],
            ]],
            'provider' => ['organization' => 'Forge', 'url' => 'https://example.test'],
            'documentationUrl' => 'https://example.test/docs',
        ];
    }

    #[Test]
    public function fetchParsesCardAndUsesBoundedTimeoutAndVersionHeader(): void
    {
        $http = new FakeBoundedClient([
            Responses::raw(json_encode(self::cardArray(), JSON_THROW_ON_ERROR)),
        ]);

        $discovery = new AgentCardDiscovery($http, new RequestFactory());
        $card      = $discovery->fetch(self::config());

        self::assertSame('researcher', $card->name);
        self::assertSame('Research agent', $card->description);
        self::assertSame('2.3.4', $card->version);
        self::assertSame('http://127.0.0.1:8080/a2a', $card->supportedInterfaces[0]['url']);
        self::assertSame(['text/plain', 'application/json'], $card->defaultOutputModes);
        self::assertCount(1, $card->skills);
        self::assertSame('research', $card->skills[0]->id);
        self::assertSame(['what is fragmentation?'], $card->skills[0]->examples);
        self::assertSame('Forge', $card->provider['organization']);
        self::assertSame('https://example.test/docs', $card->documentationUrl);

        self::assertSame([42.0], $http->timeouts);
        self::assertSame('GET', $http->requests[0]->getMethod());
        self::assertSame('http://127.0.0.1:8080/.well-known/agent-card.json', (string) $http->requests[0]->getUri());
        self::assertSame('1.0', $http->requests[0]->getHeaderLine('A2A-Version'));
    }

    #[Test]
    public function fetchHonoursCustomDiscoveryPathAndCardUrlOverride(): void
    {
        $http = new FakeBoundedClient([
            Responses::raw(json_encode(self::cardArray(), JSON_THROW_ON_ERROR)),
        ]);

        $discovery = new AgentCardDiscovery($http, new RequestFactory());
        $discovery->fetch(self::config([
            'endpoint' => 'http://127.0.0.1:8080/agents/researcher',
            'discovery_path' => '/.well-known/agents/researcher',
        ]));

        self::assertSame(
            'http://127.0.0.1:8080/.well-known/agents/researcher',
            (string) $http->requests[0]->getUri(),
        );

        $overrideHttp = new FakeBoundedClient([
            Responses::raw(json_encode(self::cardArray(), JSON_THROW_ON_ERROR)),
        ]);

        (new AgentCardDiscovery($overrideHttp, new RequestFactory()))->fetch(self::config([
            'agent_card_url' => 'https://cards.example.test/researcher.json',
        ]));

        self::assertSame(
            'https://cards.example.test/researcher.json',
            (string) $overrideHttp->requests[0]->getUri(),
        );
    }

    #[Test]
    public function fetchTransportFailureThrowsWithPreviousPreserved(): void
    {
        $failure   = FakeTransportException::connectionRefused();
        $http      = new FakeBoundedClient([$failure]);
        $discovery = new AgentCardDiscovery($http, new RequestFactory());

        try {
            $discovery->fetch(self::config());
            self::fail('Expected AgentCardDiscoveryException.');
        } catch (AgentCardDiscoveryException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
    }

    #[Test]
    public function fetchNonSuccessStatusThrows(): void
    {
        $http = new FakeBoundedClient([Responses::raw('nope', 404)]);

        $discovery = new AgentCardDiscovery($http, new RequestFactory());

        try {
            $discovery->fetch(self::config());
            self::fail('Expected AgentCardDiscoveryException.');
        } catch (AgentCardDiscoveryException $e) {
            self::assertStringContainsString('404', $e->getMessage());
        }
    }

    #[Test]
    public function fetchInvalidJsonThrows(): void
    {
        $http      = new FakeBoundedClient([Responses::raw('<html>hi</html>')]);
        $discovery = new AgentCardDiscovery($http, new RequestFactory());

        $this->expectException(AgentCardDiscoveryException::class);

        $discovery->fetch(self::config());
    }

    #[Test]
    public function parseArrayRequiresNameAndDescription(): void
    {
        $invalidCards = [
            [],
            ['name' => 'x'],
            ['description' => 'y'],
            ['name' => ' ', 'description' => 'y'],
            ['name' => 3, 'description' => 'y'],
        ];

        foreach ($invalidCards as $card) {
            try {
                AgentCardDiscovery::parseArray($card);
                self::fail('Expected AgentCardDiscoveryException for ' . json_encode($card));
            } catch (AgentCardDiscoveryException) {
                self::assertTrue(true);
            }
        }
    }

    #[Test]
    public function parseArrayDefaultsAndIgnoresMistypedOptionalFields(): void
    {
        $card = AgentCardDiscovery::parseArray([
            'name' => 'minimal',
            'description' => 'bare minimum',
            'capabilities' => 'nonsense',
            'skills' => [['no-id' => true], 'garbage', ['id' => 'ok', 'name' => 'Ok']],
            'supportedInterfaces' => [['protocolBinding' => 'JSONRPC'], ['url' => 'http://x.test/a2a']],
            'defaultInputModes' => 'text/plain',
        ]);

        self::assertSame('1.0.0', $card->version);
        self::assertSame(['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => false], $card->capabilities);
        self::assertSame(['text/plain'], $card->defaultInputModes);
        self::assertCount(1, $card->skills);
        self::assertSame('ok', $card->skills[0]->id);
        self::assertSame([['url' => 'http://x.test/a2a']], $card->supportedInterfaces);
        self::assertNull($card->provider);
    }
}
