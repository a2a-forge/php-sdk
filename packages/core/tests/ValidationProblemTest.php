<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\ValidationProblem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ValidationProblemTest extends TestCase
{
    #[Test]
    public function capturesFieldCodeAndMessage(): void
    {
        $problem = new ValidationProblem(
            'a2a-forge.client.endpoint',
            'invalid_url',
            'must be a valid http(s) URL.',
            'valid http(s) URL',
            'ftp://example.test/a2a',
        );

        self::assertSame('a2a-forge.client.endpoint', $problem->field);
        self::assertSame('invalid_url', $problem->code);
        self::assertSame('must be a valid http(s) URL.', $problem->message);
        self::assertSame('valid http(s) URL', $problem->expected);
        self::assertSame('ftp://example.test/a2a', $problem->actual);
    }

    #[Test]
    public function rendersAsFieldColonMessage(): void
    {
        $problem = new ValidationProblem(
            'a2a-forge.client.endpoint',
            'invalid_url',
            'must be a valid http(s) URL.',
        );

        self::assertSame(
            'a2a-forge.client.endpoint: must be a valid http(s) URL.',
            (string) $problem,
        );
    }

    #[Test]
    public function missingExpectedAndActualAreNull(): void
    {
        $problem = new ValidationProblem(
            'a2a-forge.client.endpoint',
            'missing_field',
            'is required and must be a non-empty string.',
        );

        self::assertNull($problem->expected);
        self::assertNull($problem->actual);
    }
}
