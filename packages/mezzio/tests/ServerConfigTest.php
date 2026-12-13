<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests;

use A2aForge\Core\A2aProtocol;
use A2aForge\Mezzio\InvalidServerConfigException;
use A2aForge\Mezzio\ServerConfig;
use A2aForge\Mezzio\Tests\Support\TestContainer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ServerConfigTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function section(array $overrides = []): array
    {
        return $overrides + [
            'agent_id' => 'test-agent',
            'base_url' => 'https://forge.test',
        ];
    }

    #[Test]
    public function defaultsAreTheProtocolAndE6Defaults(): void
    {
        $config = ServerConfig::fromArray(self::section());

        self::assertSame('test-agent', $config->agentId);
        self::assertSame('https://forge.test', $config->baseUrl);
        self::assertSame(A2aProtocol::BASE_PATH, $config->basePath);
        self::assertSame(A2aProtocol::AGENT_CARD_PATH, $config->discoveryPath);
        self::assertSame(300, $config->executionTimeoutSeconds);
        self::assertSame(60, $config->leaseSeconds);
        self::assertSame(360, $config->workerLeaseSeconds);
        self::assertSame(500, $config->workerIdleSleepMs);
    }

    #[Test]
    public function acceptsTheFullApplicationConfig(): void
    {
        $config = ServerConfig::fromArray(['a2a-forge' => self::section()]);

        self::assertSame('test-agent', $config->agentId);
    }

    #[Test]
    public function fromContainerReadsTheSection(): void
    {
        $config = ServerConfig::fromContainer(new TestContainer([
            'a2a-forge' => self::section(['base_path' => '/custom']),
        ]));

        self::assertSame('/custom', $config->basePath);
    }

    #[Test]
    public function missingRequiredValuesAreReportedTogether(): void
    {
        try {
            ServerConfig::fromArray([]);
            self::fail('Expected InvalidServerConfigException.');
        } catch (InvalidServerConfigException $e) {
            self::assertSame(2, count($e->problems));
            self::assertStringContainsString('agent_id is required', $e->getMessage());
            self::assertStringContainsString('base_url is required', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBaseUrlProvider(): iterable
    {
        yield 'query string' => ['https://forge.test?x=1'];
        yield 'fragment' => ['https://forge.test#frag'];
        yield 'credentials' => ['https://user:secret@forge.test'];
        yield 'non-http scheme' => ['ftp://forge.test'];
        yield 'relative URL' => ['/just/a/path'];
        yield 'missing host' => ['https://'];
        yield 'double dot host' => ['https://for..ge.test'];
        yield 'whitespace' => ['https://for ge.test'];
    }

    #[Test]
    #[DataProvider('invalidBaseUrlProvider')]
    public function invalidBaseUrlsAreRejected(string $baseUrl): void
    {
        $this->expectException(InvalidServerConfigException::class);
        $this->expectExceptionMessage('base_url must be a valid http(s) URL');

        ServerConfig::fromArray(self::section(['base_url' => $baseUrl]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validBaseUrlProvider(): iterable
    {
        yield 'plain host' => ['https://forge.test'];
        yield 'with port and path prefix' => ['http://localhost:8081/api'];
        yield 'underscore service host' => ['http://my_service:9000'];
        yield 'IPv6 literal' => ['http://[::1]:8080'];
        yield 'trailing slash' => ['https://forge.test/'];
    }

    #[Test]
    #[DataProvider('validBaseUrlProvider')]
    public function validBaseUrlsAreAccepted(string $baseUrl): void
    {
        $config = ServerConfig::fromArray(self::section(['base_url' => $baseUrl]));

        self::assertSame($baseUrl, $config->baseUrl);
    }

    #[Test]
    public function workerLeaseAtOrBelowExecutionTimeoutIsLoud(): void
    {
        $this->expectException(InvalidServerConfigException::class);
        $this->expectExceptionMessage('must exceed the execution timeout');

        ServerConfig::fromArray(self::section([
            'execution_timeout_seconds' => 300,
            'worker_lease_seconds'      => 300,
        ]));
    }

    #[Test]
    public function workerLeaseDefaultsToExecutionTimeoutPlusSixty(): void
    {
        $config = ServerConfig::fromArray(self::section(['execution_timeout_seconds' => 120]));

        self::assertSame(180, $config->workerLeaseSeconds);
    }

    #[Test]
    public function nonPositiveIntegersAreRejected(): void
    {
        $this->expectException(InvalidServerConfigException::class);
        $this->expectExceptionMessage('lease_seconds must be a positive integer');

        ServerConfig::fromArray(self::section(['lease_seconds' => 0]));
    }

    #[Test]
    public function numericStringIntegersAreAccepted(): void
    {
        $config = ServerConfig::fromArray(self::section(['execution_timeout_seconds' => '120']));

        self::assertSame(120, $config->executionTimeoutSeconds);
        self::assertSame(180, $config->workerLeaseSeconds);
    }

    #[Test]
    public function pathsAreNormalized(): void
    {
        $config = ServerConfig::fromArray(self::section([
            'base_path'       => '//api//v1//a2a/',
            'discovery_path'  => '/.well-known//card.json/',
        ]));

        self::assertSame('/api/v1/a2a', $config->basePath);
        self::assertSame('/.well-known/card.json', $config->discoveryPath);
    }

    #[Test]
    public function rootBasePathNormalizesToEmptyMount(): void
    {
        $config = ServerConfig::fromArray(self::section(['base_path' => '/']));

        self::assertSame('', $config->basePath);
    }

    #[Test]
    public function rootDiscoveryPathIsRejected(): void
    {
        $this->expectException(InvalidServerConfigException::class);
        $this->expectExceptionMessage('discovery_path must name a concrete path');

        ServerConfig::fromArray(self::section(['discovery_path' => '/']));
    }

    #[Test]
    public function relativePathsAreRejected(): void
    {
        $this->expectException(InvalidServerConfigException::class);
        $this->expectExceptionMessage('base_path must be an absolute path');

        ServerConfig::fromArray(self::section(['base_path' => 'a2a']));
    }

    #[Test]
    public function advertisedEndpointAppendsTheMountPathOnce(): void
    {
        $config = ServerConfig::fromArray(self::section());

        self::assertSame('https://forge.test/a2a', $config->advertisedEndpoint());
    }

    #[Test]
    public function advertisedEndpointDoesNotDuplicateAnExistingMountPath(): void
    {
        $config = ServerConfig::fromArray(self::section(['base_url' => 'https://forge.test/a2a']));

        self::assertSame('https://forge.test/a2a', $config->advertisedEndpoint());
    }

    #[Test]
    public function advertisedEndpointPreservesProxyPathPrefixes(): void
    {
        $config = ServerConfig::fromArray(self::section(['base_url' => 'https://forge.test/api/v1']));

        self::assertSame('https://forge.test/api/v1/a2a', $config->advertisedEndpoint());
    }

    #[Test]
    public function advertisedEndpointAtRootMountIsTheBaseUrl(): void
    {
        $config = ServerConfig::fromArray(self::section(['base_path' => '/']));

        self::assertSame('https://forge.test', $config->advertisedEndpoint());
    }

    #[Test]
    public function withAgentIdOverridesOnlyTheAgent(): void
    {
        $config = ServerConfig::fromArray(self::section())->withAgentId('worker-agent');

        self::assertSame('worker-agent', $config->agentId);
        self::assertSame('https://forge.test/a2a', $config->advertisedEndpoint());
    }

    #[Test]
    public function withAgentIdRejectsEmptyValues(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ServerConfig::fromArray(self::section())->withAgentId('  ');
    }
}
