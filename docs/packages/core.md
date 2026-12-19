# a2a-forge/core

**Protocol semantics — zero dependencies.**

`a2a-forge/core` is the foundation of A2A Forge. It has no framework, no
PSR, no HTTP client, and no persistence dependency. It requires only PHP ≥
8.3.

## What it provides

| Component | Purpose |
|---|---|
| `A2aClientInterface` | Protocol client contract (sendMessage, submitTask, getTask, cancelTask, waitForTask) |
| `AgentExecutorInterface` | Agent execution contract |
| `ExecutionRequest` / `ExecutionResult` | Execution input/output DTOs |
| `ExecutionEvent` | Streaming event DTO |
| `TaskExecutionService` | Coordinates execution, store writes, state transitions |
| `TaskWorker` | Claim/execute/release loop |
| `A2aMessage` | Protocol message factory |
| `A2aTaskState` | Nine-state task lifecycle enum |
| `TaskStoreInterface` | Pluggable task persistence contract |
| `InMemoryTaskStore` | Reference in-memory implementation |
| `AgentCardData`, `SkillData` | Agent card and skill DTOs |
| Exception hierarchy | Protocol, validation, transport, persistence exceptions |

## Installation

```bash
composer require a2a-forge/core:^1.0
```

## Usage example

```php
use A2aForge\Core\A2aMessage;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\InMemoryTaskStore;

$store = new InMemoryTaskStore();
$service = new TaskExecutionService(
    executor: $myExecutor,
    tasks: $store,
    listener: null,
    agentId: 'my-agent',
);

$task = $service->submit(new ExecutionRequest(
    message: A2aMessage::text('Hello', 'ctx-1'),
    taskId: 'task-1',
));
```

## Stability

Core protocol types, `AgentExecutorInterface`, `A2aClientInterface`,
`TaskStoreInterface`, and `TaskWorker` are **stable** under Semantic
Versioning.
