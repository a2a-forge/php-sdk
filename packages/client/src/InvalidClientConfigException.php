<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Core\ValidationException;

/**
 * Raised when the A2A client configuration is missing required values or
 * carries invalid ones. Carries *all* detected problems (deterministic
 * order: the order {@see ClientConfig::fromArray()} checks the fields),
 * so an operator can fix the whole configuration in one pass instead of
 * one error at a time.
 */
final class InvalidClientConfigException extends ValidationException
{
    /**
     * @param list<\A2aForge\Core\ValidationProblem> $problems
     */
    public function __construct(
        array $problems,
    ) {
        parent::__construct($problems);
    }
}
