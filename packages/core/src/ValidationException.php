<?php

declare(strict_types=1);

namespace A2aForge\Core;

use RuntimeException;

use function implode;
use function sprintf;

/**
 * Carries one or more validation problems detected at a configuration or
 * input boundary. All problems are reported at once so an operator can
 * fix the whole input in a single pass instead of one error at a time.
 *
 * Extend this exception in integration packages (e.g. client, mezzio) to
 * add package-specific context while preserving the structured problem
 * list that applications can inspect programmatically.
 *
 * @psalm-suppress ClassMustBeFinal Extended by client and mezzio packages
 *                                  outside Psalm's analysis scope.
 */
class ValidationException extends RuntimeException
{
    /**
     * @param list<ValidationProblem> $problems All detected problems, in detection order.
     */
    public function __construct(
        public readonly array $problems,
    ) {
        $descriptions = array_map(
            static fn (ValidationProblem $p): string => sprintf('%s: %s', $p->field, $p->message),
            $problems,
        );

        parent::__construct(
            'Validation failed: ' . implode('; ', $descriptions) . '.',
        );
    }

    /**
     * Return the stable error code for the first problem, or an empty
     * string when there are no problems.
     */
    public function primaryCode(): string
    {
        return $this->problems === [] ? '' : $this->problems[0]->code;
    }

    /**
     * Return all stable error codes across all problems.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return array_map(
            static fn (ValidationProblem $p): string => $p->code,
            $this->problems,
        );
    }
}
