# First Agent

A first agent implementation: a `HelloAgentExecutor` serving tasks through
Mezzio with an SQLite task store.

## Prerequisites

```bash
composer require a2a-forge/core:^1.0 a2a-forge/mezzio:^1.0 a2a-forge/storage-sqlite:^1.0
```

You also need a PSR-7/PSR-15 implementation to run Mezzio (see
[Mezzio Integration](../guides/mezzio-integration.md) for the full server stack).

## Agent executor

```php
<?php

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;

final class HelloAgentExecutor implements AgentExecutorInterface
{
    public function execute(
        ExecutionRequest $request,
        ?callable $sink = null
    ): ExecutionResult {
        $input = $request->getMessage()->text() ?? '';

        if ($sink) {
            $sink(new ExecutionResult(
                taskId: $request->taskId(),
                contextId: $request->contextId(),
                state: A2aTaskState::Working,
            ));
        }

        return new ExecutionResult(
            taskId: $request->taskId(),
            contextId: $request->contextId(),
            state: A2aTaskState::Completed,
            messages: [A2aMessage::text("Hello, $input", $request->contextId())],
        );
    }
}
```

## Task store

```php
<?php

use A2aForge\StorageSqlite\SqliteTaskStore;

$store = new SqliteTaskStore(__DIR__ . '/storage/tasks.sqlite');
```

## Server integration

See [Mezzio Integration](../guides/mezzio-integration.md) for route
registration, Agent Card endpoint, and PSR-15 handler wiring.

## What this demonstrates

- `AgentExecutorInterface.execute()` — the core extension point
- Optional streaming sink for progressive results
- State transitions (`Working` → `Completed`)
- `SqliteTaskStore` for durable persistence

## Related documentation

- [a2a-forge/core](../packages/core.md) — AgentExecutorInterface, TaskExecutionService
- [a2a-forge/storage-sqlite](../packages/storage-sqlite.md) — SqliteTaskStore implementation
- [Building an Agent](../guides/building-an-agent.md) — complete agent implementation guide
- [Mezzio Integration](../guides/mezzio-integration.md) — full server wiring
