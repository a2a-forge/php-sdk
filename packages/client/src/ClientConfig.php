<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\ValidationProblem;
use InvalidArgumentException;

use function array_key_exists;
use function ctype_digit;
use function explode;
use function filter_var;
use function is_array;
use function is_finite;
use function is_int;
use function is_numeric;
use function is_string;
use function parse_url;
use function preg_match;
use function preg_replace;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function trim;

use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;
use const PHP_URL_HOST;
use const PHP_URL_PORT;
use const PHP_URL_SCHEME;

/**
 * Typed, validated client-side A2A configuration.
 *
 * Construction is the single validation edge: `endpoint` is required and
 * must be a structurally valid http(s) URL; every problem is reported at
 * once via {@see InvalidClientConfigException}. The timeout vocabulary
 * follows E6.0.1 WS3: `transportTimeoutSeconds` bounds one HTTP request
 * (default 330s) and is deliberately independent of any operation-level
 * wait budget — no inequality between them is imposed.
 *
 * Deliberately NOT a CORE type: endpoints, discovery locations and
 * transport timeouts are integration policy. CORE never reads
 * configuration, arrays, or environment variables — hosts map their own
 * configuration into the array themselves.
 */
final readonly class ClientConfig
{
    public const DEFAULT_TRANSPORT_TIMEOUT_SECONDS = 330.0;
    public const DEFAULT_POLL_INTERVAL_MS          = 500;
    public const DEFAULT_OVERALL_TIMEOUT_SECONDS   = null;

    private const SECTION_PATH = 'a2a-forge.client';

    /**
     * @param string      $endpoint                Full JSON-RPC endpoint URL (e.g. `http://host:8080/a2a`).
     * @param string      $protocolVersion         Major.minor A2A version sent as `A2A-Version`.
     * @param float       $transportTimeoutSeconds Per-request transport timeout budget.
     * @param float|null  $overallTimeoutSeconds   Overall deadline for the whole streaming operation (null = none).
     * @param string      $discoveryPath           Normalized absolute Agent Card discovery path (origin-rooted).
     * @param string|null $agentCardUrl            Optional full Agent Card URL overriding endpoint derivation.
     * @param int         $pollIntervalMs          Poll interval for wait/budget loops.
     */
    private function __construct(
        public string $endpoint,
        public string $protocolVersion,
        public float $transportTimeoutSeconds,
        public ?float $overallTimeoutSeconds,
        public string $discoveryPath,
        public ?string $agentCardUrl,
        public int $pollIntervalMs,
    ) {
    }

    /**
     * Parses and validates a configuration array. Accepts the flat client
     * section itself (`endpoint`, …) or a full application config with the
     * section nested at `a2a-forge.client`.
     *
     * Section keys: `endpoint` (required); `protocol_version` (default
     * `1.0`), `transport_timeout_seconds` (default 330),
     * `overall_timeout_seconds` (default null = no overall deadline),
     * `discovery_path` (default `/.well-known/agent-card.json`),
     * `agent_card_url` (optional full URL), `poll_interval_ms`
     * (default 500).
     *
     * Pure: no environment reads, deterministic output for a given input.
     *
     * @param array<array-key, mixed> $config
     *
     * @throws InvalidClientConfigException Listing every problem found.
     */
    public static function fromArray(array $config): self
    {
        /** @var list<ValidationProblem> $problems */
        $problems = [];
        $client   = self::section($config);

        $endpoint = self::requiredString($client, 'endpoint', $problems);

        if ($endpoint !== '' && ! self::isValidHttpUrl($endpoint)) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.endpoint',
                'invalid_url',
                'must be a valid http(s) URL without credentials, query string, or fragment.',
                'valid http(s) URL',
                $endpoint,
            );
        }

        $protocolVersion = self::protocolVersion($client, $problems);
        $transportTimeout = self::transportTimeout($client, $problems);
        $overallTimeout   = self::overallTimeout($client, $problems);
        $discoveryPath    = self::normalizeDiscoveryPath($client, $problems);
        $agentCardUrl     = self::optionalCardUrl($client, $problems);
        $pollIntervalMs   = self::optionalPositiveInt(
            $client,
            'poll_interval_ms',
            self::DEFAULT_POLL_INTERVAL_MS,
            $problems,
        );

        if ($problems !== []) {
            throw new InvalidClientConfigException($problems);
        }

        return new self(
            $endpoint,
            $protocolVersion,
            $transportTimeout,
            $overallTimeout,
            $discoveryPath,
            $agentCardUrl,
            $pollIntervalMs,
        );
    }

    /**
     * The Agent Card URL to discover: the explicit `agent_card_url` when
     * configured, otherwise the endpoint's origin (scheme + authority)
     * plus the discovery path. Discovery paths are origin-rooted on our
     * servers (never prefixed by the RPC mount path); proxied or prefixed
     * deployments set `agent_card_url` explicitly.
     */
    public function agentCardEndpoint(): string
    {
        if ($this->agentCardUrl !== null) {
            return $this->agentCardUrl;
        }

        $scheme = (string) parse_url($this->endpoint, PHP_URL_SCHEME);
        $host   = (string) parse_url($this->endpoint, PHP_URL_HOST);
        $port   = parse_url($this->endpoint, PHP_URL_PORT);

        if (str_contains($host, ':') && ! str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        $authority = $host . ($port !== null ? ':' . $port : '');

        return $scheme . '://' . $authority . $this->discoveryPath;
    }

    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<array-key, mixed>
     */
    private static function section(array $config): array
    {
        $a2a = $config[self::SECTION_KEY_NAME] ?? null;

        if (is_array($a2a) && is_array($a2a['client'] ?? null)) {
            return $a2a['client'];
        }

        return $config;
    }

    private const SECTION_KEY_NAME = 'a2a-forge';

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function requiredString(array $values, string $key, array &$problems): string
    {
        $value = $values[$key] ?? null;

        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        $problems[] = new ValidationProblem(
            self::SECTION_PATH . '.' . $key,
            'missing_field',
            sprintf('is required and must be a non-empty string.'),
            'non-empty string',
            $value,
        );

        return '';
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function protocolVersion(array $values, array &$problems): string
    {
        $value = $values['protocol_version'] ?? null;

        if ($value === null) {
            return A2aProtocol::VERSION;
        }

        if (! is_string($value) || trim($value) === '') {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.protocol_version',
                'invalid_type',
                'must be a non-empty string.',
                'non-empty string',
                $value,
            );

            return A2aProtocol::VERSION;
        }

        $normalized = self::majorMinor(trim($value));

        if ($normalized !== A2aProtocol::VERSION) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.protocol_version',
                'invalid_value',
                sprintf('is not supported; this client speaks A2A %s.', A2aProtocol::VERSION),
                A2aProtocol::VERSION,
                trim($value),
            );

            return A2aProtocol::VERSION;
        }

        return $normalized;
    }

    private static function majorMinor(string $value): string
    {
        if (! str_starts_with($value, '1.')) {
            return $value;
        }

        $parts = explode('.', $value);

        return $parts[0] . '.' . ($parts[1] ?? '0');
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function transportTimeout(array $values, array &$problems): float
    {
        if (! array_key_exists('transport_timeout_seconds', $values) || $values['transport_timeout_seconds'] === null) {
            return self::DEFAULT_TRANSPORT_TIMEOUT_SECONDS;
        }

        $value = $values['transport_timeout_seconds'];

        if ((is_int($value) || is_numeric($value)) && is_finite((float) $value) && (float) $value > 0.0) {
            return (float) $value;
        }

        $problems[] = new ValidationProblem(
            self::SECTION_PATH . '.transport_timeout_seconds',
            'invalid_value',
            'must be a finite number greater than zero.',
            'finite number > 0',
            $value,
        );

        return self::DEFAULT_TRANSPORT_TIMEOUT_SECONDS;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function overallTimeout(array $values, array &$problems): ?float
    {
        if (! array_key_exists('overall_timeout_seconds', $values) || $values['overall_timeout_seconds'] === null) {
            return self::DEFAULT_OVERALL_TIMEOUT_SECONDS;
        }

        $value = $values['overall_timeout_seconds'];

        if ((is_int($value) || is_numeric($value)) && is_finite((float) $value) && (float) $value > 0.0) {
            return (float) $value;
        }

        $problems[] = new ValidationProblem(
            self::SECTION_PATH . '.overall_timeout_seconds',
            'invalid_value',
            'must be a finite number greater than zero.',
            'finite number > 0',
            $value,
        );

        return self::DEFAULT_OVERALL_TIMEOUT_SECONDS;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function normalizeDiscoveryPath(array $values, array &$problems): string
    {
        $value = $values['discovery_path'] ?? null;

        if ($value === null) {
            return A2aProtocol::AGENT_CARD_PATH;
        }

        if (! is_string($value)) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.discovery_path',
                'invalid_type',
                'must be a string path.',
                'string path',
                $value,
            );

            return A2aProtocol::AGENT_CARD_PATH;
        }

        $normalized = (string) preg_replace('#/+#', '/', trim($value));

        if ($normalized === '/' || $normalized === '') {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.discovery_path',
                'invalid_path',
                'must name a concrete path, not the root.',
                'non-root absolute path',
                $normalized,
            );

            return A2aProtocol::AGENT_CARD_PATH;
        }

        if (! str_starts_with($normalized, '/')) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.discovery_path',
                'invalid_path',
                'must be an absolute path starting with "/".',
                'absolute path starting with "/"',
                $normalized,
            );

            return A2aProtocol::AGENT_CARD_PATH;
        }

        return rtrim($normalized, '/');
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function optionalCardUrl(array $values, array &$problems): ?string
    {
        $value = $values['agent_card_url'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || ! self::isValidHttpUrl(trim($value))) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.agent_card_url',
                'invalid_url',
                'must be a valid http(s) URL.',
                'valid http(s) URL',
                $value,
            );

            return null;
        }

        return trim($value);
    }

    /**
     * @param array<array-key, mixed> $values
     * @param string                  $key
     * @param int                     $default
     * @param list<ValidationProblem> $problems
     */
    private static function optionalPositiveInt(array $values, string $key, int $default, array &$problems): int
    {
        if (! array_key_exists($key, $values) || $values[$key] === null) {
            return $default;
        }

        $parsed = self::positiveInt($values[$key]);

        if ($parsed === null) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.' . $key,
                'invalid_type',
                'must be a positive integer.',
                'positive integer',
                $values[$key],
            );

            return $default;
        }

        return $parsed;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && trim($value) !== '' && ctype_digit(trim($value))) {
            $parsed = (int) trim($value);

            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    /**
     * Same deliberate structural validation as the server side: absolute
     * http(s) URL with a valid host; query strings, fragments, and embedded
     * credentials are rejected because endpoints are derivation roots.
     */
    private static function isValidHttpUrl(string $url): bool
    {
        if ($url === '' || str_contains($url, '\\') || preg_match('/\s/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if ($parts['scheme'] !== 'http' && $parts['scheme'] !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return false;
        }

        $host = trim($parts['host'], '[]');

        if (str_contains($host, ':')) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$/', $host) === 1
            && ! str_contains($host, '..')
            && ! str_ends_with($host, '.');
    }
}
