# Streaming

A2A Forge supports two streaming modes:

1. **HTTP+JSON `message/stream`** — server-sent JSON events over HTTP
2. **JSON-RPC `SendStreamingMessage` over SSE** — JSON-RPC streaming over Server-Sent Events

Both deliver events through a `TaskExecutionSink` callback and support
cursor-tail delivery for resuming mid-stream.

## Streaming driver

`StreamingDriverInterface` is the extension point for transport-specific
streaming:

```php
interface StreamingDriverInterface
{
    public function stream(
        string $taskId,
        callable $onEvent,
        ?string $cursor = null
    ): void;
}
```

Hosts provide their own driver implementation based on their transport
stack (HTTP, WebSocket, SSE, etc.).

## Event delivery

Events are delivered as `ExecutionEvent` objects:

```php
final class ExecutionEvent
{
    public function __construct(
        public readonly string $type,       // 'task-started', 'task-progress', 'task-completed', 'task-failed'
        public readonly string $taskId,
        public readonly array $payload,
        public readonly ?int $cursor = null,
        public readonly ?\DateTimeImmutable $timestamp = null,
    ) {}
}
```

## Cursor-tail delivery

When a cursor is provided, the driver resumes delivery from that point,
delivering only events after the cursor. This enables clients to reconnect
and continue receiving events without duplication.

## Streaming interop limitation

Agent text rendered during streaming is delivered as `artifactUpdate`
frames rather than conversational `message` frames. This is a documented
limitation — universal streaming interop for conversational message frames
is a deferred extension point.

## Related documentation

- [a2a-forge/core](../packages/core.md) — StreamingDriverInterface, ExecutionEvent
- [a2a-forge/mezzio](../packages/mezzio.md) — AgentServer with streamingDriver parameter
- [Streaming Guide](../guides/streaming.md) — configuring a streaming driver
- [Errors and Validation](errors-and-validation.md) — sink failure errors

## Example

```php
$driver = new class implements StreamingDriverInterface {
    public function stream(string $taskId, callable $onEvent, ?string $cursor = null): void {
        // Connect to SSE endpoint, parse events, call $onEvent for each
    }
};

$server = AgentServer::create(
    config: $config,
    executor: $executor,
    cardProvider: $cardProvider,
    tasks: $store,
    responses: $responseFactory,
    streams: $streamFactory,
    streamingDriver: $driver,
);
```
