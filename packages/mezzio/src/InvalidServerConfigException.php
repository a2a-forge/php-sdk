<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use RuntimeException;

use function implode;

/**
 * Raised when the A2A server configuration is missing required values or
 * carries invalid ones. Carries *all* detected problems (deterministic
 * order: the order {@see ServerConfig::fromArray()} checks the fields),
 * so an operator can fix the whole configuration in one pass instead of
 * one error at a time.
 */
final class InvalidServerConfigException extends RuntimeException
{
    /**
     * @param list<string> $problems
     */
    public function __construct(
        public readonly array $problems,
    ) {
        parent::__construct(
            'Invalid A2A server configuration: ' . implode('; ', $problems) . '.',
        );
    }
}
