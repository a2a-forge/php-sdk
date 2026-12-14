<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests;

use A2aForge\Client\Protocol\AgentCardDiscovery;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Core\A2aClientInterface;
use A2aForge\Core\ExtendedCardClientInterface;
use A2aForge\Core\StreamingA2aClientInterface;
use A2aForge\Core\TaskListClientInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function basename;
use function class_exists;
use function file_get_contents;
use function glob;
use function implode;
use function is_array;
use function is_subclass_of;
use function json_decode;
use function ltrim;
use function sort;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function token_get_all;

use const JSON_THROW_ON_ERROR;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_STRING;

/**
 * The protocol client package must stay host-free and transport-honest:
 * no host/framework/Guzzle references in src/ (the bounded-transport
 * capability is consumed only via the client-http contract), production
 * Composer requirements limited to CORE + client-http + PSR interfaces,
 * and no optional CORE capability interface implemented implicitly.
 */
final class PackageBoundaryTest extends TestCase
{
    /** @var list<string> */
    private const FORBIDDEN_PREFIXES = [
        'devflow\\',
        'laminas\\',
        'mezzio\\',
        'symfony\\',
        'doctrine\\',
        'ramsey\\',
        'guzzlehttp\\',
        'a2aforge\\mezzio\\',
        'a2aforge\\storage\\',
    ];

    #[Test]
    public function sourcesReferenceNoForbiddenNamespaces(): void
    {
        $files = array_merge(
            glob(__DIR__ . '/../src/*.php') ?: [],
            glob(__DIR__ . '/../src/**/*.php') ?: [],
        );
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $violations = [];

            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (! is_array($token)) {
                    continue;
                }

                if ($token[0] === T_NAME_QUALIFIED || $token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_STRING) {
                    $name = strtolower(ltrim($token[1], '\\'));

                    foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                        if (str_starts_with($name, $prefix)) {
                            $violations[] = sprintf('%s matches %s', $token[1], $prefix);
                            break;
                        }
                    }
                }
            }

            self::assertSame([], $violations, basename($file) . ': ' . implode('; ', $violations));
        }
    }

    #[Test]
    public function sourcesContainNoHostStringReferences(): void
    {
        $files = glob(__DIR__ . '/../src/*.php') ?: [];

        foreach ($files as $file) {
            $content = (string) file_get_contents($file);

            foreach (['DevFlow\\', 'GuzzleHttp\\', 'KernelAgent', 'KernelResultConverter'] as $needle) {
                self::assertFalse(
                    str_contains($content, $needle),
                    sprintf('%s must not reference %s', basename($file), $needle),
                );
            }
        }
    }

    #[Test]
    public function composerRequireIsCoreClientHttpAndPsrOnly(): void
    {
        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $require  = array_keys(is_array($composer['require'] ?? null) ? $composer['require'] : []);
        sort($require);

        self::assertSame(
            [
                'a2a-forge/client-http',
                'a2a-forge/core',
                'php',
                'psr/http-client',
                'psr/http-factory',
                'psr/http-message',
            ],
            $require,
        );
    }

    #[Test]
    public function publicClassesAreAutoloadableAndClientImplementsOnlyTheCoreContract(): void
    {
        self::assertTrue(class_exists(ClientConfig::class));
        self::assertTrue(class_exists(JsonRpcA2aClient::class));
        self::assertTrue(class_exists(AgentCardDiscovery::class));

        self::assertTrue(is_subclass_of(JsonRpcA2aClient::class, A2aClientInterface::class));
        self::assertFalse(is_subclass_of(JsonRpcA2aClient::class, StreamingA2aClientInterface::class));
        self::assertFalse(is_subclass_of(JsonRpcA2aClient::class, TaskListClientInterface::class));
        self::assertFalse(is_subclass_of(JsonRpcA2aClient::class, ExtendedCardClientInterface::class));

        // Client contracts stay package-local: nothing leaked into CORE.
        self::assertFalse(class_exists('A2aForge\\Core\\ClientConfig', false));
        self::assertFalse(class_exists('A2aForge\\Client\\Http\\JsonRpcA2aClient', false));
    }
}
