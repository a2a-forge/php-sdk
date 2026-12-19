# Streaming

Configuring event-driven task execution with a streaming driver.

## Step 1: Implement a streaming driver

```php
<?php

declare(strict_types=1);

use A2aForge\Core\StreamingDriverInterface;

final class MyStreamingDriver implements StreamingDriverInterface
{
    public function stream(
        string $taskId,
        callable $onEvent,
        ?string $cursor = null
    ): void {
        // Connect to your SSE/WebSocket endpoint
        // Parse events and call $onEvent for each:
        // $onEvent(new ExecutionEvent('task-progress', $taskId, ['pct' => 50], 42));
    }
}
```

## Step 2: Wire into AgentServer

```php
use A2aForge\Mezzio\AgentServer;

$server = AgentServer::create(
    config: ServerConfig::fromArray($config),
    executor: $executor,
    cardProvider: $cardProvider,
    tasks: $store,
    responses: $responseFactory,
    streams: $streamFactory,
    streamingDriver: new MyStreamingDriver(),
);
```

## Step 3: Client consumes events

Clients connect to the streaming endpoint and receive `ExecutionEvent`
objects with cursor-tail delivery for reconnection.

## Streaming limitation

Agent text during streaming is delivered as `artifactUpdate` frames rather
than conversational `message` frames. Universal conversational streaming
interop is a deferred extension point.

## Related documentation

- [Streaming Concepts](../concepts/streaming.md) — streaming driver, event delivery, cursor-tail semantics
- [a2a-forge/core](../packages/core.md) — StreamingDriverInterface, ExecutionEvent
- [a2a-forge/mezzio](../packages/mezzio.md) — AgentServer with streamingDriver parameter
- [a2a-forge/client](../packages/client.md) — protocol client for consuming streaming events
