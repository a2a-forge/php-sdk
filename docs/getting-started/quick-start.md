# Quick Start

A minimal working example: an in-memory task store, a message executor,
protocol client, and a single send/poll cycle using only `a2a-forge/core`.

## Prerequisites

```bash
composer require a2a-forge/core:^1.0
```

## Example

```php
<?php

use A2aForge\Core\A2aMessage;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskWorker;

// 1. Create an in-memory task store
$store = new InMemoryTaskStore();

// 2. Implement an agent executor
$executor = new class implements AgentExecutorInterface {
    public function execute(
        ExecutionRequest $request,
        ?callable $sink = null
    ): ExecutionResult {
        $text = $request->getMessage()->text() ?? '';
        $message = A2aMessage::text("Echo: $text", $request->contextId());
        return new ExecutionResult(
            taskId: $request->taskId(),
            contextId: $request->contextId(),
            state: A2aTaskState::Completed,
            messages: [$message],
        );
    }
};

// 3. Wire up the execution service
$service = new TaskExecutionService(
    executor: $executor,
    tasks: $store,
    listener: null,
    agentId: 'echo-agent',
);

// 4. Submit a task
$request = new ExecutionRequest(
    message: A2aMessage::text('Hello, A2A', 'ctx-1'),
    taskId: 'task-1',
);
$result = $service->submit($request);

// 5. Poll until completion
$worker = new TaskWorker($store, $service);
$task = $worker->runOnce('task-1');

echo $task->state()->value; // 'completed'
```

## What this demonstrates

- Protocol message creation via `A2aMessage::text()`
- Task lifecycle transition (submitted → completed)
- `TaskExecutionService` coordinating execution and store writes
- `TaskWorker` single-tick poll

## Next steps

For a persistent store, swap `InMemoryTaskStore` for `SqliteTaskStore` (see
[Persistence](../concepts/persistence.md)). For a served agent, see
[First Agent](first-agent.md) and [Mezzio Integration](../guides/mezzio-integration.md).

## Related documentation

- [a2a-forge/core](../packages/core.md) — protocol types used in this example
- [First Agent](first-agent.md) — serving an agent through Mezzio
- [Building an Agent](../guides/building-an-agent.md) — implementing AgentExecutorInterface
