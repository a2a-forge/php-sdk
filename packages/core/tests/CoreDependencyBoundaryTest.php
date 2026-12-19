<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_keys;
use function array_values;
use function basename;
use function file_exists;
use function file_get_contents;
use function glob;
use function implode;
use function json_decode;
use function preg_match;
use function sort;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function token_get_all;
use function trim;

use const JSON_THROW_ON_ERROR;
use const T_CLOSE_TAG;
use const T_EVAL;
use const T_COMMENT;
use const T_CONST;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_DOC_COMMENT;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_STRING;
use const T_USE;
use const T_VARIABLE;
use const T_WHITESPACE;

/**
 * CORE dependency boundary (E6.1, hardened E6.2/F-E6.1.1-01): every file
 * under src/ is discovered automatically; tokenized name references
 * (imports incl. grouped and aliased ones, fully-qualified names,
 * class-name strings, and names built by concatenating string literals)
 * must not touch forbidden prefixes, dynamic class-loading symbols
 * (eval, class_alias) are banned, and composer "require" must stay
 * php-only. Comments and prose (including the word "Ramsey" in a
 * docblock) are not references.
 *
 * Deliberate limit: names assembled at runtime from non-literal parts
 * (variables, sprintf patterns, chr()) cannot be proven statically
 * without a full analyzer; this guard covers the realistic literal and
 * import shapes, which is where accidental coupling actually enters.
 */
final class CoreDependencyBoundaryTest extends TestCase
{
    /** @var list<string> */
    private const FORBIDDEN_PREFIXES = [
        'devflow\\',
        'psr\\',
        'mezzio\\',
        'laminas\\',
        'symfony\\',
        'doctrine\\',
        'guzzlehttp\\',
        'ramsey\\',
        'a2aforge\\mezzio',
        'a2aforge\\client',
        'a2aforge\\storage',
    ];

    #[Test]
    public function coreSourcesReferenceNoForbiddenNamespaces(): void
    {
        $files = self::srcFiles();

        self::assertNotEmpty($files, 'packages/core/src/ must contain the extracted CORE files');

        foreach ($files as $file) {
            $violations = [];

            foreach (self::referencedNames((string) file_get_contents($file)) as $reference) {
                foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                    if (self::matchesPrefix($reference, $prefix)) {
                        $violations[] = $reference . ' matches forbidden prefix ' . $prefix;
                        break;
                    }
                }
            }

            self::assertSame(
                [],
                $violations,
                basename($file) . ' forbidden references: ' . implode('; ', $violations),
            );
        }
    }

    #[Test]
    public function coreDeclaresOnlyTheCoreNamespace(): void
    {
        foreach (self::srcFiles() as $file) {
            $code = (string) file_get_contents($file);

            self::assertStringContainsString(
                'namespace A2aForge\\Core;',
                $code,
                basename($file) . ' must declare namespace A2aForge\\Core',
            );
            self::assertStringNotContainsString(
                'namespace A2aForge\\Core\\',
                $code,
                basename($file) . ' sub-namespaces belong to sibling packages, not CORE',
            );
        }
    }

    #[Test]
    public function composerRequireIsPhpOnly(): void
    {
        $path = __DIR__ . '/../composer.json';

        self::assertFileExists($path);

        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $require  = array_keys($composer['require'] ?? []);

        sort($require);

        self::assertSame(['php'], $require, 'CORE runtime requirements must be php only (zero PSR/framework deps)');

        $devRequire = array_keys($composer['require-dev'] ?? []);
        sort($devRequire);

        // Dev tooling only: test runner + coding-standard checker +
        // static analyzer. Any new dev dependency must be allowlisted here
        // deliberately.
        foreach ($devRequire as $package) {
            self::assertContains(
                $package,
                ['phpunit/phpunit', 'squizlabs/php_codesniffer', 'vimeo/psalm'],
                'CORE dev requirements must stay test tooling only',
            );
        }
    }

    #[Test]
    public function coreSourcesCallNoForbiddenSymbols(): void
    {
        foreach (self::srcFiles() as $file) {
            // Strip comments so prose mentioning a symbol (e.g. the
            // TaskWorker docblock explaining it does NOT call it) is not
            // a false positive; only real code tokens are scanned.
            $code = self::stripComments((string) file_get_contents($file));

            foreach (['set_time_limit(', 'getenv(', '$_ENV', '$_SERVER', 'class_alias('] as $symbol) {
                self::assertStringNotContainsString(
                    $symbol,
                    $code,
                    basename($file) . ' must not use ' . $symbol,
                );
            }

            self::assertSame(
                0,
                preg_match('/(?<![A-Za-z0-9_\\\\])env\\s*\\(/', $code),
                basename($file) . ' must not call env()',
            );

            foreach (token_get_all($code) as $token) {
                self::assertFalse(
                    is_array($token) && $token[0] === T_EVAL,
                    basename($file) . ' must not use eval()',
                );
            }
        }
    }

    #[Test]
    public function coreSourcesConstructNoForbiddenNamesFromConcatenatedLiterals(): void
    {
        foreach (self::srcFiles() as $file) {
            $violations = [];

            foreach (self::concatenatedLiteralValues((string) file_get_contents($file)) as $value) {
                foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                    if (self::matchesPrefix($value, $prefix)) {
                        $violations[] = $value . ' matches forbidden prefix ' . $prefix;
                        break;
                    }
                }
            }

            self::assertSame(
                [],
                $violations,
                basename($file) . ' concatenated literals: ' . implode('; ', $violations),
            );
        }
    }

    /**
     * Evaluate chains of string literals joined by the '.' operator
     * ('Psr\\' . 'Log\\Logger') and return the lowercased results.
     * Non-literal operands break the chain.
     *
     * @return list<string>
     */
    private static function concatenatedLiteralValues(string $code): array
    {
        $tokens = token_get_all($code);
        $count  = count($tokens);
        $values = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            $value = self::unquote($token[1]);
            $j     = $i;

            while (true) {
                $dot = self::nextMeaningful($tokens, $j);

                if ($dot !== '.') {
                    break;
                }

                $nextIndex = self::indexOfToken($tokens, $dot, $j);

                if ($nextIndex === null) {
                    break;
                }

                $operand = self::nextMeaningful($tokens, $nextIndex);

                if (! is_array($operand) || $operand[0] !== T_CONSTANT_ENCAPSED_STRING) {
                    break;
                }

                $value .= self::unquote($operand[1]);
                $j      = self::indexOfToken($tokens, $operand, $nextIndex) ?? $j;
            }

            if ($j > $i) {
                $values[] = strtolower(ltrim($value, '\\'));
                $i        = $j;
            }
        }

        return array_values(array_unique($values));
    }

    private static function unquote(string $literal): string
    {
        $quote = $literal[0] ?? '';
        $inner = substr($literal, 1, -1);

        if ($quote === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $inner);
        }

        return str_replace(['\\\\', '\\"'], ['\\', '"'], $inner);
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private static function indexOfToken(array $tokens, array|string $needle, int $after): ?int
    {
        $count = count($tokens);

        for ($i = $after + 1; $i < $count; $i++) {
            if ($tokens[$i] === $needle) {
                return $i;
            }
        }

        return null;
    }

    private static function stripComments(string $code): string
    {
        $stripped = '';

        foreach (token_get_all($code) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }

            $stripped .= is_array($token) ? $token[1] : $token;
        }

        return $stripped;
    }

    /** @return list<string> */
    private static function srcFiles(): array
    {
        $files = glob(__DIR__ . '/../src/*.php');

        self::assertIsArray($files);

        return array_values(array_filter($files, static fn (string $f): bool => file_exists($f)));
    }

    /**
     * @return list<string>
     */
    private static function referencedNames(string $code): array
    {
        $tokens     = token_get_all($code);
        $count      = count($tokens);
        $references = [];
        $inUseGroup = false;
        $groupPrefix = '';

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token)) {
                if ($token === '{' && $inUseGroup) {
                    $inUseGroup = false;
                }

                continue;
            }

            [$id] = $token;

            if ($id === T_DOC_COMMENT || $id === T_VARIABLE) {
                continue;
            }

            if ($id === T_USE) {
                $next = self::nextMeaningful($tokens, $i);

                if (is_array($next) && ($next[0] === T_NAME_QUALIFIED || $next[0] === T_NAME_FULLY_QUALIFIED)) {
                    $groupPrefix = strtolower(ltrim($next[1], '\\')) . '\\';
                    $inUseGroup  = true;
                }

                continue;
            }

            if ($id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) {
                $references[] = strtolower(ltrim($token[1], '\\'));
                continue;
            }

            if ($id === T_STRING) {
                $candidate = strtolower($token[1]);

                if ($inUseGroup) {
                    $candidate = $groupPrefix . $candidate;
                }

                $references[] = $candidate;
                continue;
            }

            if ($id === T_CONST) {
                continue;
            }

            if ($id === T_CONSTANT_ENCAPSED_STRING && str_contains($token[1], '\\')) {
                $value = trim($token[1], '\'"');

                if ($value !== '') {
                    $references[] = strtolower(ltrim($value, '\\'));
                }
            }
        }

        return array_values(array_unique($references));
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private static function nextMeaningful(array $tokens, int $index): array|string|null
    {
        $count = count($tokens);

        for ($i = $index + 1; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token)) {
                if ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                return $token;
            }

            if (trim($token) !== '' && $token !== '(' && $token !== ')') {
                return $token;
            }
        }

        return null;
    }

    private static function matchesPrefix(string $reference, string $prefix): bool
    {
        $reference = strtolower(ltrim($reference, '\\'));
        $prefix    = strtolower(ltrim($prefix, '\\'));

        if ($reference === $prefix) {
            return true;
        }

        $needle = str_ends_with($prefix, '\\') ? $prefix : $prefix . '\\';

        return strlen($reference) > strlen($needle) && substr($reference, 0, strlen($needle)) === $needle;
    }
}
