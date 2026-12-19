# a2a-forge/storage-sqlite

**PDO-SQLite durable task store.**

`a2a-forge/storage-sqlite` provides a SQLite task store with atomic
claiming, leasing, and WAL mode for concurrent access. It depends on `core`
and requires `ext-pdo` + `ext-pdo_sqlite`.

## What it provides

| Component | Purpose |
|---|---|
| `SqliteTaskStore` | SQLite task store implementing `TaskStoreInterface` |

## Installation

```bash
composer require a2a-forge/storage-sqlite:^1.0
```

Requires `a2a-forge/core` ^1.0, `ext-pdo`, and `ext-pdo_sqlite`.

## Usage example

```php
use A2aForge\StorageSqlite\SqliteTaskStore;

$store = new SqliteTaskStore(
    path: __DIR__ . '/storage/tasks.sqlite',
    leaseSeconds: 300,
);
```

Constructor parameters:

| Parameter | Type | Default | Description |
|---|---|---|---|
| `path` | string | required | SQLite database file path |
| `leaseSeconds` | int | 300 | Task lease duration in seconds |

## Guarantees

- Atomic claiming via conditional UPDATE
- Lease expiration for crash recovery
- WAL mode for concurrent read/write
- Parameterized queries (no string interpolation)

## Schema

The store creates its own schema on first use:

```sql
CREATE TABLE IF NOT EXISTS tasks (
    task_id TEXT PRIMARY KEY,
    context_id TEXT NOT NULL,
    state TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    leased_at INTEGER,
    lease_seconds INTEGER,
    payload TEXT NOT NULL
);
```
