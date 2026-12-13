<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Factory;

use A2aForge\Core\TaskWorker;
use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\ServerConfig;
use Psr\Container\ContainerInterface;

use function gethostname;
use function getmypid;
use function is_array;
use function is_bool;
use function is_string;
use function sprintf;
use function trim;

use const PHP_OS_FAMILY;

/**
 * Builds the worker that drains the A2A task queue.
 *
 * Lease and idle sleep come from the typed {@see ServerConfig}; the
 * pairing between worker lease and executor ceiling is validated
 * there (loudly) instead of clamped here. Per-process worker options
 * live in the nested `a2a-forge.worker` configuration section: `id`
 * (default: host-OS-PID), `resumable` (default: false), and `verbose`
 * (default: true). Whether a worker resumes claimed Working records
 * is an explicit host decision — there is no per-agent special case.
 *
 * Deliberately not registered by this package's `ConfigProvider`:
 * hosting the worker loop (process entry point, signal handling,
 * SAPI limits) is a host responsibility.
 */
final class TaskWorkerFactory
{
    public function __invoke(ContainerInterface $container): TaskWorker
    {
        $server = AgentServer::resolve($container);
        $config = $server->config();
        $worker = $this->workerSection($container);

        return new TaskWorker(
            $server->tasks(),
            $server->executionService(),
            $this->workerId($worker),
            $config->workerLeaseSeconds,
            $config->workerIdleSleepMs,
            $this->boolOption($worker, 'verbose', true),
            $this->boolOption($worker, 'resumable', false),
        );
    }

    /**
     * @param array<array-key, mixed> $worker
     */
    private function workerId(array $worker): string
    {
        $id = $worker['id'] ?? null;

        if (is_string($id) && trim($id) !== '') {
            return trim($id);
        }

        $host = gethostname();

        return sprintf(
            '%s-%s-%s',
            $host === false ? 'worker' : $host,
            PHP_OS_FAMILY,
            (string) getmypid(),
        );
    }

    /**
     * @param array<array-key, mixed> $worker
     */
    private function boolOption(array $worker, string $key, bool $default): bool
    {
        $value = $worker[$key] ?? null;

        return is_bool($value) ? $value : $default;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function workerSection(ContainerInterface $container): array
    {
        /** @var mixed $config */
        $config = $container->has('config') ? $container->get('config') : null;

        if (! is_array($config)) {
            return [];
        }

        $section = is_array($config[ServerConfig::SECTION_KEY] ?? null)
            ? $config[ServerConfig::SECTION_KEY]
            : [];
        $worker = is_array($section['worker'] ?? null) ? $section['worker'] : [];

        return $worker;
    }
}
