# A2A Forge Mezzio Example

Mezzio-based A2A 1.0.0 example with a separate worker and a streaming client.
Supports both SQLite (default) and PostgreSQL storage backends.

## Prerequisites

- PHP 8.3+
- Composer dependencies installed (`composer install`)
- `ext-pdo` and `ext-pdo_sqlite` (SQLite, default)
- `ext-pdo` and `ext-pdo_pgsql` (PostgreSQL backend)

## Storage Backend Selection

The storage backend is selected via configuration, without changing application code:

| Environment Variable | Default | Description |
|----------------------|---------|-------------|
| `A2A_STORAGE_BACKEND` | `sqlite` | `sqlite` or `postgresql` |
| `A2A_SQLITE_DATABASE_PATH` | `data/a2a-tasks.db` | SQLite database file path (sqlite only) |
| `A2A_PG_HOST` | `localhost` | PostgreSQL host (postgresql only) |
| `A2A_PG_PORT` | `5432` | PostgreSQL port (postgresql only) |
| `A2A_PG_DBNAME` | `a2a_forge` | PostgreSQL database name (postgresql only) |
| `A2A_PG_USER` | `null` | PostgreSQL user (postgresql only) |
| `A2A_PG_PASSWORD` | `null` | PostgreSQL password (postgresql only) |
| `A2A_PG_SSLMODE` | `prefer` | PostgreSQL SSL mode (postgresql only) |

### SQLite (default)

No configuration needed. The worker and server share `data/a2a-tasks.db`.

```bash
Terminal 1 (worker):
php worker.php

Terminal 2 (server):
php -S 127.0.0.1:8098 public/index.php

Terminal 3 (client):
php example.php "Hello agent!"
```

### PostgreSQL

1. Install and start PostgreSQL (e.g. via Docker):

```bash
docker run --rm --name a2a-pg-test -p 5433:5432 \
    -e POSTGRES_DB=a2a_forge_test -e POSTGRES_PASSWORD=postgres \
    postgres:16-alpine
```

2. Run the worker and server with PostgreSQL backend:

```bash
Terminal 1 (worker):
A2A_STORAGE_BACKEND=postgresql \
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
php worker.php

Terminal 2 (server):
A2A_STORAGE_BACKEND=postgresql \
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
php -S 127.0.0.1:8098 public/index.php

Terminal 3 (client):
php example.php "Hello agent!"
```

The PostgreSQL store applies its schema automatically on first use
(`CREATE TABLE IF NOT EXISTS`); no manual migration is required.

### Multi-worker (PostgreSQL only)

PostgreSQL's MVCC + `SELECT FOR UPDATE` claiming supports multiple worker
processes accessing the same database concurrently:

```bash
Terminal 1 (worker 1):
A2A_STORAGE_BACKEND=postgresql \
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
WORKER_ID=worker-1 php worker.php

Terminal 2 (worker 2):
A2A_STORAGE_BACKEND=postgresql \
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
WORKER_ID=worker-2 php worker.php

Terminal 3 (server):
A2A_STORAGE_BACKEND=postgresql \
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
php -S 127.0.0.1:8098 public/index.php

Terminal 4 (client):
php example.php "Hello agent!"
```

Each task is claimed by exactly one worker via `SELECT ... FOR UPDATE`
compare-and-swap; workers never claim the same task twice.

## Tests

Run the PostgreSQL-backed TCK (Binding Equivalence + Streaming) tests:

```bash
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_tck \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
php vendor/bin/phpunit --no-coverage test/AppTest/PostgreSqlTckTest.php
```

Run the multi-worker integration test against real PostgreSQL:

```bash
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
php test-multi-worker.php
```

## TCK Validation

Run the JSON-RPC and HTTP+JSON TCK suites against the PostgreSQL-backed
Mezzio SUT:

```bash
# Start the server (PostgreSQL backend)
A2A_STORAGE_BACKEND=postgresql \
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
php -S 127.0.0.1:8098 public/index.php &

# Start a worker
A2A_STORAGE_BACKEND=postgresql \
A2A_PG_HOST=localhost A2A_PG_PORT=5433 A2A_PG_DBNAME=a2a_forge_test \
A2A_PG_USER=postgres A2A_PG_PASSWORD=postgres \
php worker.php &

# Run the client against the live server
php example.php "Hello agent!"
```

Do not use the single-threaded PHP built-in server to draw conclusions about
concurrent SSE behavior; use the Swoole server (`composer run serve-swoole`)
for concurrent streaming tests.

### Swoole Runtime Configuration

The Swoole server runs in `SWOOLE_BASE` mode with `enable_coroutine => true`
and a single worker (`worker_num` defaults to 1). This mode:

- **Serializes request processing** — each request runs to completion before
  the next one begins. This is safe with SQLite's WAL mode (no database
  locking conflicts) but limits concurrent throughput.
- **Requires `enable_coroutine => true`** — the SSE streaming implementation
  uses `Swoole\Coroutine::sleep()`, which is unavailable in SWOOLE_BASE with
  coroutines disabled.
- **Is not suitable for high-concurrency SSE streaming** — the TCK's
  `TestStreamEventOrdering` and `test_extensions_header_accepted` tests time
  out under concurrent load because SWOOLE_BASE processes requests serially.
  For production concurrent workloads, use `SWOOLE_PROCESS` mode with the
  PostgreSQL backend (which supports multi-worker concurrency via MVCC + row
  locking instead of SQLite WAL).

SWOOLE_PROCESS with SQLite was tested and rejected: multiple workers contend
on the SQLite file, producing `database is locked` errors. PostgreSQL is the
recommended backend for concurrent production deployments.

## SQLite versus PostgreSQL

| Aspect | SQLite | PostgreSQL |
|--------|--------|------------|
| Concurrency | WAL + `busy_timeout` + `BEGIN IMMEDIATE` | MVCC + `SELECT FOR UPDATE` |
| Multi-worker | Single writer at a time | Multiple concurrent workers |
| Connection | Single file path | Host/port/dbname/user/password |
| Schema | Auto-created on first use | Auto-created on first use |
