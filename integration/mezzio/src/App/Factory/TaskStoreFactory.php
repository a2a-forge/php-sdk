<?php

declare(strict_types=1);

namespace App\Factory;

use A2aForge\Core\TaskStoreInterface;
use A2aForge\Storage\PostgreSql\PostgreSqlTaskStore;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use Psr\Container\ContainerInterface;
use RuntimeException;

use function dirname;
use function extension_loaded;
use function is_array;

/**
 * Creates the A2A task store, selecting SQLite (default) or PostgreSQL
 * based on the `a2a-forge.storage.backend` configuration key.
 *
 * SQLite remains the default backend; PostgreSQL is opt-in via environment
 * configuration and requires ext-pdo_pgsql.
 */
final class TaskStoreFactory
{
    public function __invoke(ContainerInterface $container): TaskStoreInterface
    {
        $config  = $container->get('config');
        $section = is_array($config['a2a-forge'] ?? null) ? $config['a2a-forge'] : [];
        $storage = is_array($section['storage'] ?? null) ? $section['storage'] : [];

        $backend = $storage['backend'] ?? 'sqlite';

        if ($backend === 'postgresql') {
            if (! extension_loaded('pdo_pgsql')) {
                throw new RuntimeException(
                    'PostgreSQL storage backend selected but ext-pdo_pgsql is not installed.'
                );
            }

            $pg = is_array($storage['postgresql'] ?? null) ? $storage['postgresql'] : [];

            return new PostgreSqlTaskStore([
                'host'     => $pg['host'] ?? 'localhost',
                'port'     => $pg['port'] ?? 5432,
                'dbname'   => $pg['dbname'] ?? 'a2a_forge',
                'user'     => $pg['user'] ?? null,
                'password' => $pg['password'] ?? null,
                'sslmode'  => $pg['sslmode'] ?? 'prefer',
            ]);
        }

        $sqlite       = is_array($storage['sqlite'] ?? null) ? $storage['sqlite'] : [];
        $databasePath = $sqlite['database_path']
            ?? ($section['database_path'] ?? null)
            ?? dirname(__DIR__, 2) . '/data/a2a-tasks.db';

        return new SqliteTaskStore($databasePath);
    }
}
