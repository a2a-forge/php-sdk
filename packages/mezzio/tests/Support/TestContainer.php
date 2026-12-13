<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Support;

use Closure;
use Psr\Container\ContainerInterface;
use RuntimeException;

use function array_key_exists;

/**
 * Minimal PSR-11 container for factory tests: a config array plus a map of
 * pre-registered services, and nothing else.
 */
final class TestContainer implements ContainerInterface
{
    /**
     * @param array<string, mixed>           $config
     * @param array<string, object|callable> $services
     */
    public function __construct(
        private array $config = [],
        private array $services = [],
    ) {
    }

    public function get(string $id): mixed
    {
        if ($id === 'config') {
            return $this->config;
        }

        if (array_key_exists($id, $this->services)) {
            $service = $this->services[$id];

            return $service instanceof Closure ? $service($this) : $service;
        }

        throw new RuntimeException('Unexpected service requested: ' . $id);
    }

    public function has(string $id): bool
    {
        return $id === 'config' || array_key_exists($id, $this->services);
    }
}
