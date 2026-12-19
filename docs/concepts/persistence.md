# Persistence

A2A Forge provides pluggable task persistence through `TaskStoreInterface`.
Hosts choose the store that fits their deployment — in-memory for tests,
SQLite for single-node production, or a custom implementation for other
backends.

## TaskStoreInterface

```php
interface TaskStoreInterface
{
    public function save(Task $task): void;
    public function find(string $taskId): ?Task;
    public function findByContext(string $contextId): array;
    public function claim(string $taskId, int $leaseSeconds): bool;
    public function release(string $taskId): void;
    public function extendLease(string $taskId, int $leaseSeconds): bool;
    public function delete(string $taskId): void;
}
```

## In-memory store (reference)

`InMemoryTaskStore` is the reference implementation. Use it for tests and
prototypes. It is not persistent across process restarts.

```php
use A2aForge\Core\InMemoryTaskStore;

$store = new InMemoryTaskStore();
```

## SQLite store (production)

`SqliteTaskStore` provides durable persistence using PDO-SQLite with atomic
task claiming and leasing:

```php
use A2aForge\StorageSqlite\SqliteTaskStore;

$store = new SqliteTaskStore(__DIR__ . '/storage/tasks.sqlite', leaseSeconds: 300);
```

### SQLite guarantees

- Atomic claiming via `UPDATE ... WHERE task_id = ? AND (leased_at IS NULL OR leased_at + lease_seconds < ?)`
- Lease expiration for crash recovery
- WAL mode for concurrent read/write access
- Parameterized queries throughout (no string interpolation)

## Task worker

`TaskWorker` runs the claim/execute/release loop:

```php
use A2aForge\Core\TaskWorker;

$worker = new TaskWorker($store, $service);
$task = $worker->runOnce('task-1');  // claim → execute → release
```

### Claim semantics

- A task can only be claimed if it has no active lease
- Leases expire after `leaseSeconds` (crash recovery)
- `extendLease()` renews a lease mid-execution
- `release()` frees the task after completion or failure

## Related documentation

- [a2a-forge/core](../packages/core.md) — TaskStoreInterface, TaskWorker
- [a2a-forge/storage-sqlite](../packages/storage-sqlite.md) — SqliteTaskStore implementation
- [Custom Storage](../guides/custom-storage.md) — implementing TaskStoreInterface for custom backends
- [Tasks and Messages](tasks-and-messages.md) — task lifecycle and states
