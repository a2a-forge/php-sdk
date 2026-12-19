<?php

declare(strict_types=1);

namespace A2aForge\Core;

use function sprintf;

/**
 * A single validation problem with a stable error code, a precise field
 * path, and a human-readable description.
 *
 * Error codes are stable across releases and form part of the public
 * contract. Applications may match on `$code` programmatically.
 *
 * Error codes:
 *  - `missing_field` — required field absent or empty
 *  - `invalid_type` — value is not the expected type
 *  - `invalid_value` — value fails semantic constraints
 *  - `invalid_url` — URL is not a valid http(s) endpoint
 *  - `invalid_enum` — value not in the accepted set
 *  - `invalid_path` — path is not valid (not absolute, is root, …)
 *  - `cross_field_constraint` — cross-field relationship violated
 */
final readonly class ValidationProblem
{
    /**
     * @param non-empty-string $field       Dot-separated field path (e.g. `a2a-forge.client.endpoint`).
     * @param non-empty-string $code        Stable error code.
     * @param non-empty-string $message     Human-readable description of the problem.
     * @param mixed|null       $expected    Expected type or value, when safe to disclose.
     * @param mixed|null       $actual      Actual value received, when safe to disclose.
     */
    public function __construct(
        public string $field,
        public string $code,
        public string $message,
        public mixed $expected = null,
        public mixed $actual = null,
    ) {
    }

    /**
     * Debug rendering of the problem: `field: message`.
     */
    public function __toString(): string
    {
        return sprintf('%s: %s', $this->field, $this->message);
    }
}
