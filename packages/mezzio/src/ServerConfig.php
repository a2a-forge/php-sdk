<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\ValidationProblem;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;

use function array_key_exists;
use function ctype_digit;
use function filter_var;
use function is_array;
use function is_int;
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
use const PHP_URL_PATH;

/**
 * Typed, validated server-side A2A configuration.
 *
 * Hosts build this value object (or let {@see fromContainer()} build it
 * from the `a2a-forge` configuration section); factories consume it
 * instead of walking raw configuration arrays. Construction is the
 * single validation edge: required values (`agent_id`, `base_url`) must
 * be present and valid, optional tunables fall back to the documented
 * defaults below, and every problem is reported at once via
 * {@see InvalidServerConfigException}.
 *
 * Deliberately NOT a CORE type: mount paths, advertised URLs and
 * worker/store lease pairing are integration/composition policy. CORE
 * never reads configuration, arrays, or environment variables — hosts
 * that source values from environment variables map them into the
 * configuration array themselves.
 *
 * Timeout model: `executionTimeoutSeconds` bounds one executor run
 * (host/executor ceiling, default 300s); `leaseSeconds` is the store
 * claim lease (default 60s, renewed by heartbeat on progress events);
 * `workerLeaseSeconds` must exceed the execution ceiling (default:
 * ceiling + 60) — a shorter worker lease would let another worker claim
 * a task that is still running.
 */
final readonly class ServerConfig
{
    public const SECTION_KEY = 'a2a-forge';

    public const DEFAULT_EXECUTION_TIMEOUT_SECONDS = 300;
    public const DEFAULT_LEASE_SECONDS             = 60;
    public const DEFAULT_WORKER_IDLE_SLEEP_MS      = 500;
    public const DEFAULT_STREAM_POLL_INTERVAL_MS   = 100;
    public const DEFAULT_STREAM_PAGE_SIZE          = 100;

    private const SECTION_PATH = 'a2a-forge';

    /**
     * @param string $basePath Normalized mount path: '' for a root mount,
     *                         otherwise an absolute path without trailing slash.
     * @param string $discoveryPath Normalized absolute discovery path
     *                              (never prefixed by $basePath).
     */
    private function __construct(
        public string $agentId,
        public string $baseUrl,
        public string $basePath,
        public string $discoveryPath,
        public int $executionTimeoutSeconds,
        public int $leaseSeconds,
        public int $workerLeaseSeconds,
        public int $workerIdleSleepMs,
        public int $streamPollIntervalMs = self::DEFAULT_STREAM_POLL_INTERVAL_MS,
        public int $streamPageSize = self::DEFAULT_STREAM_PAGE_SIZE,
        public int $streamMaxLifetimeSeconds = 0,
    ) {
    }

    /**
     * Builds the configuration from a container's `config` service: the
     * `a2a-forge` section is read and passed to {@see fromArray()}.
     *
     * @throws InvalidServerConfigException
     */
    public static function fromContainer(ContainerInterface $container): self
    {
        /** @var mixed $config */
        $config = $container->has('config') ? $container->get('config') : [];
        $config = is_array($config) ? $config : [];

        return self::fromArray($config);
    }

    /**
     * Parses and validates a configuration array. Accepts either the full
     * application config (section read from `a2a-forge`) or the flat
     * `a2a-forge` section itself.
     *
     * Section keys: `agent_id` and `base_url` (required); `base_path`
     * (default `/a2a`), `discovery_path` (default
     * `/.well-known/agent-card.json`), `execution_timeout_seconds`
     * (default 300), `lease_seconds` (default 60),
     * `worker_lease_seconds` (default: execution timeout + 60),
     * `worker_idle_sleep_ms` (default 500),
     * `stream_poll_interval_ms` (default 100), `stream_page_size`
     * (default 100), `stream_max_lifetime_seconds` (default 0 =
     * unlimited stream lifetime).
     *
     * Pure: no environment reads, deterministic output for a given input.
     *
     * @param array<array-key, mixed> $config
     * @throws InvalidServerConfigException Listing every problem found.
     */
    public static function fromArray(array $config): self
    {
        /** @var list<ValidationProblem> $problems */
        $problems = [];
        $a2a      = array_key_exists(self::SECTION_KEY, $config) ? self::section($config) : $config;

        $agentId = self::requiredString($a2a, 'agent_id', self::SECTION_PATH, $problems);
        $baseUrl = self::requiredString($a2a, 'base_url', self::SECTION_PATH, $problems);

        if ($baseUrl !== '' && ! self::isValidHttpUrl($baseUrl)) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.base_url',
                'invalid_url',
                'must be a valid http(s) URL without credentials, query string, or fragment.',
                'valid http(s) URL',
                $baseUrl,
            );
        }

        $basePath = self::normalizePath(
            $a2a,
            'base_path',
            A2aProtocol::BASE_PATH,
            true,
            self::SECTION_PATH,
            $problems,
        );
        $discoveryPath = self::normalizePath(
            $a2a,
            'discovery_path',
            A2aProtocol::AGENT_CARD_PATH,
            false,
            self::SECTION_PATH,
            $problems,
        );

        $executionTimeout = self::optionalPositiveInt(
            $a2a,
            'execution_timeout_seconds',
            self::DEFAULT_EXECUTION_TIMEOUT_SECONDS,
            self::SECTION_PATH,
            $problems,
        );
        $leaseSeconds = self::optionalPositiveInt(
            $a2a,
            'lease_seconds',
            self::DEFAULT_LEASE_SECONDS,
            self::SECTION_PATH,
            $problems,
        );
        $workerLeaseSeconds = self::optionalPositiveInt(
            $a2a,
            'worker_lease_seconds',
            $executionTimeout + 60,
            self::SECTION_PATH,
            $problems,
        );
        $workerIdleSleepMs = self::optionalPositiveInt(
            $a2a,
            'worker_idle_sleep_ms',
            self::DEFAULT_WORKER_IDLE_SLEEP_MS,
            self::SECTION_PATH,
            $problems,
        );

        $streamPollIntervalMs = self::optionalPositiveInt(
            $a2a,
            'stream_poll_interval_ms',
            self::DEFAULT_STREAM_POLL_INTERVAL_MS,
            self::SECTION_PATH,
            $problems,
        );
        $streamPageSize = self::optionalPositiveInt(
            $a2a,
            'stream_page_size',
            self::DEFAULT_STREAM_PAGE_SIZE,
            self::SECTION_PATH,
            $problems,
        );
        $streamMaxLifetimeSeconds = self::optionalNonNegativeInt(
            $a2a,
            'stream_max_lifetime_seconds',
            0,
            self::SECTION_PATH,
            $problems,
        );

        // Lease <-> executor-ceiling pairing: the worker can only renew
        // its lease from progress events, and an agent turn is one
        // blocking call bounded by the execution timeout. A lease at or
        // below the ceiling lets a live worker lose its task to another
        // worker mid-run (duplicate execution); expiry must only signal
        // death.
        if ($workerLeaseSeconds <= $executionTimeout) {
            $problems[] = new ValidationProblem(
                self::SECTION_PATH . '.worker_lease_seconds',
                'cross_field_constraint',
                sprintf(
                    'must exceed the execution timeout (%ds); a shorter lease lets another worker claim a task that is still running.',
                    $executionTimeout,
                ),
                'integer > ' . $executionTimeout,
                $workerLeaseSeconds,
            );
        }

        if ($problems !== []) {
            throw new InvalidServerConfigException($problems);
        }

        return new self(
            $agentId,
            $baseUrl,
            $basePath,
            $discoveryPath,
            $executionTimeout,
            $leaseSeconds,
            $workerLeaseSeconds,
            $workerIdleSleepMs,
            $streamPollIntervalMs,
            $streamPageSize,
            $streamMaxLifetimeSeconds,
        );
    }

    /**
     * The endpoint URL this server advertises (e.g. in Agent Card
     * `supportedInterfaces[].url`): the public base URL plus the mount
     * path, without ever duplicating the mount path when the base URL
     * (or its path prefix, e.g. behind a reverse proxy) already ends
     * with it.
     */
    public function advertisedEndpoint(): string
    {
        $trimmedBase = rtrim($this->baseUrl, '/');

        if ($this->basePath === '') {
            return $trimmedBase;
        }

        $baseUrlPath = parse_url($trimmedBase, PHP_URL_PATH);

        if (is_string($baseUrlPath) && str_ends_with(rtrim($baseUrlPath, '/'), $this->basePath)) {
            return $trimmedBase;
        }

        return $trimmedBase . $this->basePath;
    }

    /**
     * Composition requires exactly one copier: a worker process may
     * select a different agent id for that process only, overriding the
     * configured agent.
     *
     * @throws InvalidArgumentException When $agentId is empty.
     */
    public function withAgentId(string $agentId): self
    {
        if (trim($agentId) === '') {
            throw new InvalidArgumentException('Agent id must be a non-empty string.');
        }

        return new self(
            trim($agentId),
            $this->baseUrl,
            $this->basePath,
            $this->discoveryPath,
            $this->executionTimeoutSeconds,
            $this->leaseSeconds,
            $this->workerLeaseSeconds,
            $this->workerIdleSleepMs,
            $this->streamPollIntervalMs,
            $this->streamPageSize,
            $this->streamMaxLifetimeSeconds,
        );
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private static function section(array $config): array
    {
        return is_array($config[self::SECTION_KEY] ?? null) ? $config[self::SECTION_KEY] : [];
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function requiredString(array $values, string $key, string $path, array &$problems): string
    {
        $value = $values[$key] ?? null;

        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        $problems[] = new ValidationProblem(
            $path . '.' . $key,
            'missing_field',
            'is required and must be a non-empty string.',
            'non-empty string',
            $value,
        );

        return '';
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function optionalPositiveInt(
        array $values,
        string $key,
        int $default,
        string $path,
        array &$problems,
    ): int {
        if (! array_key_exists($key, $values) || $values[$key] === null) {
            return $default;
        }

        $parsed = self::positiveInt($values[$key]);

        if ($parsed === null) {
            $problems[] = new ValidationProblem(
                $path . '.' . $key,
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
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function optionalNonNegativeInt(
        array $values,
        string $key,
        int $default,
        string $path,
        array &$problems,
    ): int {
        if (! array_key_exists($key, $values) || $values[$key] === null) {
            return $default;
        }

        $parsed = self::nonNegativeInt($values[$key]);

        if ($parsed === null) {
            $problems[] = new ValidationProblem(
                $path . '.' . $key,
                'invalid_type',
                'must be a non-negative integer.',
                'non-negative integer',
                $values[$key],
            );

            return $default;
        }

        return $parsed;
    }

    private static function nonNegativeInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && trim($value) !== '' && ctype_digit(trim($value))) {
            return (int) trim($value);
        }

        return null;
    }

    /**
     * Normalizes a mount/discovery path exactly like the route registrar:
     * trimmed, duplicate separators collapsed, must be absolute, no
     * trailing slash. The root path `/` normalizes to '' and is only
     * accepted when $allowRoot is true (base path); a discovery path must
     * name a concrete path.
     *
     * @param array<array-key, mixed> $values
     * @param list<ValidationProblem> $problems
     */
    private static function normalizePath(
        array $values,
        string $key,
        string $default,
        bool $allowRoot,
        string $path,
        array &$problems,
    ): string {
        $value = $values[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        if (! is_string($value)) {
            $problems[] = new ValidationProblem(
                $path . '.' . $key,
                'invalid_type',
                'must be a string path.',
                'string path',
                $value,
            );

            return $default;
        }

        $normalized = (string) preg_replace('#/+#', '/', trim($value));

        if ($normalized === '/') {
            if ($allowRoot) {
                return '';
            }

            $problems[] = new ValidationProblem(
                $path . '.' . $key,
                'invalid_path',
                'must name a concrete path, not the root.',
                'non-root absolute path',
                $normalized,
            );

            return $default;
        }

        if (! str_starts_with($normalized, '/')) {
            $problems[] = new ValidationProblem(
                $path . '.' . $key,
                'invalid_path',
                'must be an absolute path starting with "/".',
                'absolute path starting with "/"',
                $normalized,
            );

            return $default;
        }

        return rtrim($normalized, '/');
    }

    /**
     * Deliberate structural URL validation: absolute http(s) URL with a
     * valid host; query strings, fragments, and embedded credentials are
     * rejected because base URLs are derivation roots — appending the
     * base path after a query or fragment would corrupt the endpoint.
     * Hosts may be DNS names (underscores allowed for internal service
     * names, which FILTER_VALIDATE_URL rejects) or IPv6 literals; ports
     * must be in range when present.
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
