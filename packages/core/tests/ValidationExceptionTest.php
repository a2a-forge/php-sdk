<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\ValidationException;
use A2aForge\Core\ValidationProblem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ValidationExceptionTest extends TestCase
{
    #[Test]
    public function aggregatesAllProblemsAndReportsThemOnce(): void
    {
        $problems = [
            new ValidationProblem('a2a-forge.client.endpoint', 'invalid_url', 'bad URL.'),
            new ValidationProblem('a2a-forge.client.poll_interval_ms', 'invalid_type', 'must be a positive integer.'),
        ];

        $exception = new ValidationException($problems);

        self::assertSame($problems, $exception->problems);
        self::assertSame('invalid_url', $exception->primaryCode());
        self::assertSame(['invalid_url', 'invalid_type'], $exception->codes());
        self::assertStringContainsString('Validation failed:', $exception->getMessage());
        self::assertStringContainsString('a2a-forge.client.endpoint: bad URL.', $exception->getMessage());
        self::assertStringContainsString('a2a-forge.client.poll_interval_ms: must be a positive integer.', $exception->getMessage());
    }

    #[Test]
    public function emptyProblemListHasEmptyCodesAndPrimaryCode(): void
    {
        $exception = new ValidationException([]);

        self::assertSame('', $exception->primaryCode());
        self::assertSame([], $exception->codes());
    }
}
