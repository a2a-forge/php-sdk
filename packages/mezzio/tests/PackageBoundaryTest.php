<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function class_exists;
use function file_get_contents;
use function glob;
use function implode;
use function is_array;
use function json_decode;
use function sort;
use function sprintf;
use function str_contains;
use function strtolower;

use const JSON_THROW_ON_ERROR;

/**
 * The Mezzio package must stay host-free and independently
 * installable: no host-framework or upstream-host references in
 * src/, no client-package dependency, and production Composer
 * requirements limited to CORE plus the declared PSR/Mezzio/Diactoros
 * set.
 */
final class PackageBoundaryTest extends TestCase
{
    /** @var list<string> */
    private const FORBIDDEN = [
        'DevFlow',
        'Mona',
        'Ramsey',
        'GuzzleHttp',
        'KernelAgent',
        'KernelState',
        'KernelTask',
        'KernelResult',
        'KernelMetadata',
    ];

    #[Test]
    public function sourcesReferenceNoHostTypes(): void
    {
        $files = array_merge(
            glob(__DIR__ . '/../src/*.php') ?: [],
            glob(__DIR__ . '/../src/**/*.php') ?: [],
        );
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $content = (string) file_get_contents($file);

            foreach (self::FORBIDDEN as $needle) {
                self::assertFalse(
                    str_contains($content, $needle),
                    sprintf('%s must not reference %s', $file, $needle),
                );
            }
        }
    }

    #[Test]
    public function composerRequireHasNoClientOrHostPackages(): void
    {
        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $require  = array_keys(is_array($composer['require'] ?? null) ? $composer['require'] : []);
        sort($require);

        self::assertSame(
            [
                'a2a-forge/core',
                'laminas/laminas-diactoros',
                'mezzio/mezzio',
                'php',
                'psr/container',
                'psr/http-factory',
                'psr/http-message',
                'psr/http-server-handler',
            ],
            $require,
        );

        self::assertFalse(str_contains(implode("\n", $require), 'client'));
    }

    #[Test]
    public function publicClassesAreAutoloadableWithoutTheHostRuntime(): void
    {
        self::assertTrue(class_exists(\A2aForge\Mezzio\AgentServer::class));
        self::assertTrue(class_exists(\A2aForge\Mezzio\ServerConfig::class));
        self::assertTrue(class_exists(\A2aForge\Mezzio\ConfigProvider::class));
        self::assertTrue(class_exists(\A2aForge\Mezzio\A2aRouteRegistrar::class));
        self::assertTrue(class_exists(\A2aForge\Mezzio\Handler\JsonRpcHandler::class));
        self::assertTrue(class_exists(\A2aForge\Mezzio\Handler\RestHandler::class));
        self::assertTrue(class_exists(\A2aForge\Mezzio\Handler\AgentCardHandler::class));

        // Composition types are package-local, never leaked into CORE.
        self::assertFalse(class_exists('A2aForge\\Core\\ServerConfig', false));
        self::assertFalse(class_exists('A2aForge\\Core\\AgentServer', false));
    }
}
