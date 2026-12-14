<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use RuntimeException;

/**
 * Internal control-flow signal: a mid-stream frame carried a
 * protocol error object instead of a StreamResponse. Thrown by
 * the per-binding unwrappers and converted by the abstract
 * streaming client into a Failed result — never escapes the
 * public client API.
 *
 * @internal
 */
final class RemoteStreamErrorException extends RuntimeException
{
    /**
     * @param array<string, mixed> $error decoded protocol error object
     */
    public function __construct(
        public readonly array $error,
    ) {
        parent::__construct('Remote stream error frame.');
    }
}
