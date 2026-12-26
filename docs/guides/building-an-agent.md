# Building an Agent

Implementing an `AgentExecutorInterface` is the core extension point for
any A2A Forge agent. This guide walks through a complete example.

## Step 1: Implement the executor

```php
<?php

declare(strict_types=1);

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;

final class MyAgentExecutor implements AgentExecutorInterface
{
    public function execute(
        ExecutionRequest $request,
        ?ExecutionEventSink $events = null,
    ): ExecutionResult {
        $taskId = $request->taskId ?? '';
        $contextId = $request->message->contextId ?? '';
        $input = $request->message->plainText();

        // Optional: report progress via the event sink
        $events?->onEvent(new ExecutionEvent(
            $taskId,
            $contextId,
            ExecutionEventType::StateChanged,
            state: TaskState::Working,
        ));

        // Do work...
        $output = $this->process($input);

        return new ExecutionResult(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Completed,
            messages: [Message::text($output, $contextId)],
        );
    }

    private function process(string $input): string
    {
        return strtoupper($input);
    }
}
```

## Step 2: Wire into a server

See [Mezzio Integration](mezzio-integration.md) for full server wiring,
or use `TaskExecutionService` directly for programmatic use:

```php
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\InMemoryTaskStore;

$service = new TaskExecutionService(
    executor: new MyAgentExecutor(),
    tasks: new InMemoryTaskStore(),
    listener: null,
    agentId: 'my-agent',
);
```

## Step 3: Handle errors

Wrap executor logic in try/catch and return `failed` results:

```php
use A2aForge\Core\A2aError;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;

try {
    $output = strtoupper($request->message->plainText());

    return new ExecutionResult(
        taskId: $request->taskId ?? '',
        contextId: $request->message->contextId ?? '',
        state: TaskState::Completed,
        messages: [Message::text($output, $request->message->contextId ?? '')],
    );
} catch (\Throwable $e) {
    return new ExecutionResult(
        taskId: $request->taskId ?? '',
        contextId: $request->message->contextId ?? '',
        state: TaskState::Failed,
        error: A2aError::internalError($e->getMessage()),
    );
}
```

## Best practices

- Keep the executor stateless; inject dependencies through the constructor
- Use the sink for progress reporting during long-running work
- Never throw from `execute()` — catch and return `failed` results
- Validate input early and return `rejected` for invalid requests

## Related documentation

- [a2a-forge/core](../packages/core.md) — AgentExecutorInterface, TaskExecutionService, TaskWorker
- [Mezzio Integration](mezzio-integration.md) — full server wiring for Mezzio
- [Errors and Validation](../concepts/errors-and-validation.md) — error taxonomy and exception handling
- [First Agent](../getting-started/first-agent.md) — minimal agent example
