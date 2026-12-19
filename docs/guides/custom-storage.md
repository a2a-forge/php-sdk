# Custom Storage

Implementing `TaskStoreInterface` for a custom persistence backend.

## Step 1: Implement the interface

```php
<?php

declare(strict_types=1);

use A2aForge\Core\TaskStoreInterface;
use A2aForge\Core\Task;

final class MyCustomStore implements TaskStoreInterface
{
    public function save(Task $task): void
    {
        // Persist task to your backend
    }

    public function find(string $taskId): ?Task
    {
        // Load task by ID
    }

    public function findByContext(string $contextId): array
    {
        // Load all tasks for a context
    }

    public function claim(string $taskId, int $leaseSeconds): bool
    {
        // Atomically claim the task; return false if already leased
    }

    public function release(string $taskId): void
    {
        // Release the lease
    }

    public function extendLease(string $taskId, int $leaseSeconds): bool
    {
        // Renew the lease; return false if not held
    }

    public function delete(string $taskId): void
    {
        // Delete the task
    }
}
```

## Step 2: Wire into the server

```php
use A2aForge\Mezzio\AgentServer;

$server = AgentServer::create(
    config: ServerConfig::fromArray($config),
    executor: $executor,
    cardProvider: $cardProvider,
    tasks: new MyCustomStore(),
    responses: $responseFactory,
    streams: $streamFactory,
);
```

## Claim semantics

- `claim()` must be atomic — only one caller can hold a lease
- Leases expire after `leaseSeconds` for crash recovery
- `extendLease()` renews mid-execution
- `release()` frees the task after completion or failure

## Testing

Use `InMemoryTaskStore` for unit tests and your custom store for
integration tests.

## Related documentation

- [Persistence Concepts](../concepts/persistence.md) — TaskStoreInterface, task stores, leasing
- [a2a-forge/core](../packages/core.md) — TaskStoreInterface, TaskWorker, InMemoryTaskStore
- [a2a-forge/storage-sqlite](../packages/storage-sqlite.md) — SqliteTaskStore implementation reference
- [Building an Agent](building-an-agent.md) — wiring a custom store into an agent
