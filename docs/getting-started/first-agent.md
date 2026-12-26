# First Agent

A first agent implementation: a `HelloAgentExecutor` serving tasks through
Mezzio with an SQLite task store.

## Prerequisites

```bash
composer require a2a-forge/core:^2.0 a2a-forge/mezzio:^2.0 a2a-forge/storage-sqlite:^2.0
```

You also need a PSR-7/PSR-15 implementation to run Mezzio (see
[Mezzio Integration](../guides/mezzio-integration.md) for the full server stack).

## Agent executor

```php
<?php

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;

final class HelloAgentExecutor implements AgentExecutorInterface
{
    public function execute(
        ExecutionRequest $request,
        ?ExecutionEventSink $events = null,
    ): ExecutionResult {
        $taskId = $request->taskId ?? '';
        $contextId = $request->message->contextId ?? '';
        $input = $request->message->plainText();

        $events?->onEvent(new ExecutionEvent(
            $taskId,
            $contextId,
            ExecutionEventType::StateChanged,
            state: TaskState::Working,
        ));

        return new ExecutionResult(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Completed,
            messages: [Message::text("Hello, $input", $contextId)],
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
