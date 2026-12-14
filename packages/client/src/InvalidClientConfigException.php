<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use RuntimeException;

use function implode;

/**
 * Raised when the A2A client configuration is missing required values or
 * carries invalid ones. Carries *all* detected problems (deterministic
 * order: the order {@see ClientConfig::fromArray()} checks the fields),
 * so an operator can fix the whole configuration in one pass instead of
 * one error at a time.
 */
final class InvalidClientConfigException extends RuntimeException
{
    /**
     * @param list<string> $problems
     */
    public function __construct(
        public readonly array $problems,
    ) {
        parent::__construct(
            'Invalid A2A client configuration: ' . implode('; ', $problems) . '.',
        );
    }
}
