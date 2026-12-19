<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests;

use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\InvalidClientConfigException;
use A2aForge\Core\A2aProtocol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function var_export;

final class ClientConfigTest extends TestCase
{
    #[Test]
    public function defaultsAreApplied(): void
    {
        $config = ClientConfig::fromArray(['endpoint' => 'http://127.0.0.1:8080/a2a']);

        self::assertSame('http://127.0.0.1:8080/a2a', $config->endpoint);
        self::assertSame(A2aProtocol::VERSION, $config->protocolVersion);
        self::assertSame(330.0, $config->transportTimeoutSeconds);
        self::assertSame(A2aProtocol::AGENT_CARD_PATH, $config->discoveryPath);
        self::assertNull($config->agentCardUrl);
        self::assertSame(500, $config->pollIntervalMs);
    }

    #[Test]
    public function nestedSectionIsAccepted(): void
    {
        $config = ClientConfig::fromArray([
            'a2a-forge' => [
                'client' => [
                    'endpoint' => 'https://agents.example.test/a2a',
                    'transport_timeout_seconds' => 12.5,
                    'poll_interval_ms' => 250,
                ],
            ],
        ]);

        self::assertSame('https://agents.example.test/a2a', $config->endpoint);
        self::assertSame(12.5, $config->transportTimeoutSeconds);
        self::assertSame(250, $config->pollIntervalMs);
    }

    #[Test]
    public function agentCardEndpointDerivesFromOriginAndDiscoveryPath(): void
    {
        $config = ClientConfig::fromArray([
            'endpoint' => 'http://127.0.0.1:8080/agents/researcher/a2a',
            'discovery_path' => '/.well-known/agents/researcher',
        ]);

        self::assertSame(
            'http://127.0.0.1:8080/.well-known/agents/researcher',
            $config->agentCardEndpoint(),
        );
    }

    #[Test]
    public function agentCardUrlOverrideWinsOverDerivation(): void
    {
        $config = ClientConfig::fromArray([
            'endpoint' => 'http://127.0.0.1:8080/a2a',
            'agent_card_url' => 'https://cards.example.test/researcher.json',
        ]);

        self::assertSame('https://cards.example.test/researcher.json', $config->agentCardEndpoint());
    }

    #[Test]
    public function discoveryPathIsNormalizedLikeTheServerSide(): void
    {
        $config = ClientConfig::fromArray([
            'endpoint' => 'http://127.0.0.1:8080/a2a',
            'discovery_path' => '//.well-known//agent-card.json/',
        ]);

        self::assertSame('/.well-known/agent-card.json', $config->discoveryPath);
    }

    #[Test]
    public function patchProtocolVersionIsReducedToMajorMinor(): void
    {
        $config = ClientConfig::fromArray([
            'endpoint' => 'http://127.0.0.1:8080/a2a',
            'protocol_version' => '1.0.3',
        ]);

        self::assertSame('1.0', $config->protocolVersion);
    }

    #[Test]
    public function problemsAreAggregatedInOneException(): void
    {
        try {
            ClientConfig::fromArray([
                'endpoint' => 'ftp://127.0.0.1/a2a?token=secret',
                'protocol_version' => '2.0',
                'transport_timeout_seconds' => 0,
                'discovery_path' => '/',
                'poll_interval_ms' => -1,
            ]);
            self::fail('Expected InvalidClientConfigException.');
        } catch (InvalidClientConfigException $e) {
            self::assertCount(5, $e->problems);

            $fields = array_map(
                static fn (\A2aForge\Core\ValidationProblem $p): string => $p->field,
                $e->problems,
            );
            self::assertContains('a2a-forge.client.endpoint', $fields);
            self::assertContains('a2a-forge.client.protocol_version', $fields);
            self::assertContains('a2a-forge.client.transport_timeout_seconds', $fields);
            self::assertContains('a2a-forge.client.discovery_path', $fields);
            self::assertContains('a2a-forge.client.poll_interval_ms', $fields);
        }
    }

    #[Test]
    public function missingEndpointIsAProblem(): void
    {
        $this->expectException(InvalidClientConfigException::class);

        ClientConfig::fromArray([]);
    }

    #[DataProvider('invalidEndpoints')]
    #[Test]
    public function structurallyInvalidEndpointsAreRejected(string $endpoint): void
    {
        $this->expectException(InvalidClientConfigException::class);

        ClientConfig::fromArray(['endpoint' => $endpoint]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEndpoints(): array
    {
        return [
            'no scheme' => ['127.0.0.1/a2a'],
            'ftp scheme' => ['ftp://127.0.0.1/a2a'],
            'embedded credentials' => ['http://user:pass@127.0.0.1/a2a'],
            'query string' => ['http://127.0.0.1/a2a?x=1'],
            'fragment' => ['http://127.0.0.1/a2a#frag'],
            'backslash' => ['http://127.0.0.1\\a2a'],
            'whitespace' => ['http://127.0.0.1/a 2a'],
            'bad port' => ['http://127.0.0.1:99999/a2a'],
        ];
    }

    #[Test]
    public function validEndpointShapesAreAccepted(): void
    {
        $valid = array_filter([
            'http://localhost/a2a',
            'https://agents.example.test:8443/prefix/a2a',
            'http://[::1]:8080/a2a',
            'http://researcher.internal:9000/a2a',
        ]);

        foreach ($valid as $endpoint) {
            $config = ClientConfig::fromArray(['endpoint' => $endpoint]);
            self::assertSame($endpoint, $config->endpoint);
        }
    }

    #[Test]
    public function nonPositiveOrNonFiniteTimeoutsAreRejected(): void
    {
        foreach ([0, -5, 0.0, 'INF', 'abc'] as $timeout) {
            try {
                ClientConfig::fromArray([
                    'endpoint' => 'http://127.0.0.1:8080/a2a',
                    'transport_timeout_seconds' => $timeout,
                ]);
                self::fail('Expected InvalidClientConfigException for timeout ' . var_export($timeout, true));
            } catch (InvalidClientConfigException $e) {
                self::assertSame(
                    'a2a-forge.client.transport_timeout_seconds',
                    $e->problems[0]->field,
                );
                self::assertSame(
                    'invalid_value',
                    $e->problems[0]->code,
                );
            }
        }
    }

    #[Test]
    public function overallTimeoutNullIsAllowed(): void
    {
        $config = ClientConfig::fromArray([
            'endpoint' => 'http://127.0.0.1:8080/a2a',
            'overall_timeout_seconds' => null,
        ]);
        self::assertNull($config->overallTimeoutSeconds);
    }

    #[Test]
    public function overallTimeoutMissingIsNull(): void
    {
        $config = ClientConfig::fromArray(['endpoint' => 'http://127.0.0.1:8080/a2a']);
        self::assertNull($config->overallTimeoutSeconds);
    }

    #[Test]
    public function overallTimeoutPositiveIsAccepted(): void
    {
        $config = ClientConfig::fromArray([
            'endpoint' => 'http://127.0.0.1:8080/a2a',
            'overall_timeout_seconds' => 42.5,
        ]);
        self::assertSame(42.5, $config->overallTimeoutSeconds);
    }

    #[DataProvider('invalidOverallTimeouts')]
    #[Test]
    public function invalidOverallTimeoutsAreRejected(mixed $timeout): void
    {
        try {
            ClientConfig::fromArray([
                'endpoint' => 'http://127.0.0.1:8080/a2a',
                'overall_timeout_seconds' => $timeout,
            ]);
            self::fail('Expected InvalidClientConfigException for overall_timeout_seconds ' . var_export($timeout, true));
        } catch (InvalidClientConfigException $e) {
            self::assertSame(
                'a2a-forge.client.overall_timeout_seconds',
                $e->problems[0]->field,
            );
            self::assertSame('invalid_value', $e->problems[0]->code);
        }
    }

    /**
     * @return array<string, array{mixed>}
     */
    public static function invalidOverallTimeouts(): array
    {
        return [
            'zero' => [0],
            'negative' => [-5],
            'negative float' => [-0.5],
            'zero float' => [0.0],
            'non-numeric string' => ['abc'],
            'infinity string' => ['INF'],
        ];
    }
}
