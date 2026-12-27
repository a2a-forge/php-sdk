# A2A Forge — PostgreSQL Task Store

`a2a-forge/storage-postgresql` is the durable, multi-process implementation of the
A2A Forge CORE task-store contract, `A2aForge\Core\TaskStoreInterface`, backed
by PostgreSQL via PDO.

It is the store that makes asynchronous A2A execution real against a server
database: the process that serves HTTP and the process that runs the work are
separate, and the only thing they share is this database.

## Requirements

- PHP >= 8.3
- `ext-pdo`
- `ext-pdo_pgsql`
- `a2a-forge/core` ^2.0
- PostgreSQL >= 13

No PSR packages, no framework, no Doctrine ORM, and no database abstraction
library are required — the store speaks PDO directly.

## Installation

From Packagist:

```bash
composer require a2a-forge/storage-postgresql:^2.0
```

During monorepo development (before the 2.0.0 tag), reference
the in-tree packages with path repositories:

```json
{
    "repositories": [
        {"type": "path", "url": "/path/to/a2a-forge", "options": {"symlink": true}},
        {"type": "path", "url": "/path/to/a2a-forge/packages/storage-postgresql", "options": {"symlink": true}}
    ],
    "require": {
        "a2a-forge/core": "^2.0",
        "a2a-forge/storage-postgresql": "^2.0"
    }
}
```

## Database creation and initialization

There is nothing to migrate by hand. Constructing the store (first use)
applies the schema with `CREATE TABLE IF NOT EXISTS` statements, so a fresh
database yields ready tables and an existing database is reused unchanged:

```php
<?php

use A2aForge\Core\TaskExecutionService;
use A2aForge\Storage\PostgreSql\PostgreSqlTaskStore;

$store = new PostgreSqlTaskStore([
    'host'     => 'localhost',
    'port'     => 5432,
    'dbname'   => 'a2a_forge',
    'user'     => 'app',
    'password' => 'secret',
    'sslmode'  => 'prefer',
]);

$service = new TaskExecutionService($executor, $store, null, 'my-agent');
```

The constructor signature is
`__construct(array $dsn, int $leaseSeconds = 60)` where `$dsn` accepts:

| Key | Type | Default | Description |
|-----|------|---------|-------------|
| `host` | string | `'localhost'` | PostgreSQL host |
| `port` | int\|string | `5432` | PostgreSQL port |
| `dbname` | string | **(required)** | Database name |
| `user` | string | `null` | Connecting user |
| `password` | string | `null` | User password |
| `sslmode` | string | `'prefer'` | SSL mode passed to libpq |

## Basic usage

The store is a plain `TaskStoreInterface`; wire it into CORE's
`TaskExecutionService` (the single lifecycle/persistence owner) and,
typically, CORE's `TaskWorker` in a separate process:

```php
<?php

use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskWorker;
use A2aForge\Storage\PostgreSql\PostgreSqlTaskStore;

$store   = new PostgreSqlTaskStore($dsn);
$service = new TaskExecutionService($executor, $store, null, 'my-agent');

// Worker process:
$worker = new TaskWorker($store, $service, 'worker-1');
$worker->run(); // drains the queue; Ctrl-C / supervisor stops the process
```

## Transaction and concurrency behavior

This is the central reason for this package. PostgreSQL MVCC provides
stronger concurrency guarantees than SQLite:

- **Readers never block writers and writers never block readers.** No WAL
  mode or `busy_timeout` is needed — PostgreSQL's MVCC handles it natively.
- **`claimNext()`** runs inside a transaction with `SELECT ... FOR UPDATE`,
  taking a row lock before the compare-and-swap `UPDATE ... WHERE state = ?
  AND ...`. Of two workers racing for the same task, exactly one observes a
  zero-row update and reports no work.
- **Runnable** means `Submitted`, or `Working` with an expired (or absent)
  lease. A live lease blocks everyone, including its owner; restart recovery
  is the expired-lease path. Execution is at-least-once, not exactly-once.
- **`appendEvent()`** takes `pg_advisory_xact_lock(hashtext(task_id))`
  inside its transaction, so per-task database sequence allocation is atomic.
  No duplicate or missing database sequence numbers occur under concurrent
  appends from multiple workers.
- **`snapshotWithCursor()`** reads the task record and the latest database
  sequence in one read transaction under MVCC, so an event appended
  concurrently either is fully visible in both or in neither.
- **Message-ID uniqueness** is enforced by a partial unique index
  (`message_id` where not null); duplicate submissions surface as the CORE
  `invalidRequest` error and are resolved idempotently by the service.

## Schema

Tables: `a2a_tasks` (one row per task) and `a2a_task_events` (append-only
history, `ON DELETE CASCADE` from tasks), plus claim/retention/message
indexes.

- `a2a_task_events.id` is `SERIAL` (auto-incrementing surrogate key).
- `a2a_task_events.seq` is the per-task, gap-free, 1-based database sequence,
  assigned inside the append transaction under `pg_advisory_xact_lock`.
- A unique index on `(task_id, seq)` prevents duplicate sequence numbers.
- Indexes support the claim query (`state, lease_expires_at, created_at`),
  ListTasks cursor pagination (`updated_at DESC, task_id DESC`), and
  retention purging (`state, completed_at`).

## Implemented contracts

The store implements all three CORE interfaces:

- `TaskStoreInterface` — create, get, has, all, saveResult, findByMessageId,
  transition, appendEvent, appendDiagnostic, requestCancel, isCancelRequested,
  claimNext, heartbeat, purgeExpiredTerminalTasks
- `TaskListStoreInterface` (extends `TaskStoreInterface`) — listTasks with
  context/status/timestamp filtering and cursor-based pagination
- `TaskEventCursorReaderInterface` (S0/G3) — eventsAfter() and
  snapshotWithCursor() for stateless cursor-based event reads

A convenience `history()` accessor (beyond the interface) is provided for
tests and diagnostics, mirroring `InMemoryTaskStore` and `SqliteTaskStore`.

## Differences from SQLite

| Aspect | SQLite (`storage-sqlite`) | PostgreSQL (`storage-postgresql`) |
|--------|---------------------------|-----------------------------------|
| Connection | Single file path | Host/port/dbname/user/password DSN array |
| Concurrency model | WAL + busy_timeout + `BEGIN IMMEDIATE` | MVCC + `SELECT FOR UPDATE` + advisory locks |
| Sequence allocation | `COALESCE(MAX(seq), 0) + 1` | `pg_advisory_xact_lock` + `MAX(seq) + 1` |
| Auto-increment | `AUTOINCREMENT` | `SERIAL` |
| Unique violation detection | Message string match | SQLSTATE `23505` |
| File permissions | `chmod 0640` after creation | N/A (database-level access control) |
| Schema migration | `CREATE TABLE IF NOT EXISTS` + `ALTER TABLE ADD COLUMN` | `CREATE TABLE IF NOT EXISTS` + `CREATE INDEX IF NOT EXISTS` |

## Testing

The package includes a PostgreSQL integration test suite that runs against a
real PostgreSQL database. Unit tests run without a database; integration
tests require one.

### Unit tests

```bash
cd packages/storage-postgresql
composer install
php vendor/bin/phpunit -c phpunit.xml.dist
```

Unit tests do not require PostgreSQL (they test pure logic if any exist).

### Integration tests

Integration tests require a running PostgreSQL instance. Start one with Docker:

```bash
docker run --rm --name a2a-pg-test -p 5433:5432 \
    -e POSTGRES_DB=a2a_forge_test -e POSTGRES_PASSWORD=postgres \
    postgres:16-alpine
```

Then run with connection details via environment variables:

```bash
export A2A_PG_HOST=localhost
export A2A_PG_PORT=5433
export A2A_PG_DBNAME=a2a_forge_test
export A2A_PG_USER=postgres
export A2A_PG_PASSWORD=postgres
php vendor/bin/phpunit -c phpunit.xml.dist
```

Integration tests cover:

- Task creation, retrieval, and state transitions
- Event persistence, ordering, and monotonic database sequences
- Cursor-based event reads (`eventsAfter`, `snapshotWithCursor`)
- Task listing with filtering and pagination
- Concurrent claiming from multiple workers (exactly one winner)
- Concurrent appends producing gap-free sequences
- Transaction rollback on failed transitions
- Retention-based purging with event cascade deletion
- Message-ID uniqueness and idempotency
- Error handling (unknown task, invalid cursor, etc.)

Tests do **not** silently skip when PostgreSQL is unavailable — they fail
with a connection error, making it obvious that a database is required.

## What is deliberately not included

- No connection pooling or migration CLI.
- No Doctrine ORM or DBAL dependency.
- No Mezzio or client package dependency.
- No listener invocation: lifecycle notification and listener-failure
  isolation remain `TaskExecutionService` responsibilities.
- No host-specific run-state port: hosts compose or decorate this store on
  their side.

## License

Apache-2.0 — see `LICENSE` in the repository root.
