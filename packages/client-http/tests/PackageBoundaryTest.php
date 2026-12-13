<?php

declare(strict_types=1);

namespace A2aForge\Client\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function basename;
use function class_exists;
use function count;
use function file_get_contents;
use function glob;
use function interface_exists;
use function implode;
use function is_array;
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
 * The transport package must stay host-free: no Mona, framework, or
 * sibling-package references in src/, and production Composer
 * requirements limited to CORE, Guzzle, and the PSR interfaces it
 * directly uses. (Static scanning cannot see names assembled at runtime
 * from non-literal parts; that remains a documented limit, as in CORE's
 * boundary test.)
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
        'a2aforge\\mezzio\\',
        'a2aforge\\storage\\',
        'a2aforge\\client\\http\\tests\\',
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
        foreach (glob(__DIR__ . '/../src/*.php') ?: [] as $file) {
            $content = (string) file_get_contents($file);

            foreach (['DevFlow\\', 'Ramsey\\', 'GuzzleHttp\\Client ', 'Mona\\'] as $needle) {
                self::assertFalse(
                    str_contains($content, $needle),
                    sprintf('%s must not reference %s', basename($file), $needle),
                );
            }
        }
    }

    #[Test]
    public function composerRequireIsCoreGuzzleAndPsrInterfacesOnly(): void
    {
        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $require  = array_keys(is_array($composer['require'] ?? null) ? $composer['require'] : []);
        sort($require);

        self::assertSame(
            [
                'a2a-forge/core',
                'guzzlehttp/guzzle',
                'php',
                'psr/http-client',
                'psr/http-message',
            ],
            $require,
        );
    }

    #[Test]
    public function publicClassesAreAutoloadableIndependently(): void
    {
        self::assertTrue(interface_exists(\A2aForge\Client\Http\BoundedHttpClientInterface::class));
        self::assertTrue(class_exists(\A2aForge\Client\Http\GuzzleBoundedHttpClient::class));
        self::assertTrue(class_exists(\A2aForge\Client\Http\ResponseSizeExceededException::class));

        // Transport contracts are package-local: nothing leaked into CORE.
        self::assertFalse(class_exists('A2aForge\\Core\\BoundedHttpClientInterface', false));

        self::assertSame(3, count([
            \A2aForge\Client\Http\BoundedHttpClientInterface::class,
            \A2aForge\Client\Http\GuzzleBoundedHttpClient::class,
            \A2aForge\Client\Http\ResponseSizeExceededException::class,
        ]));
    }
}
