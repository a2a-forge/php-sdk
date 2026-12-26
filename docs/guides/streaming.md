# Streaming

Streaming tasks over HTTP+JSON (`POST /message:stream`) and JSON-RPC
(`SendStreamingMessage` over SSE). The server persists execution events and
tails them from a database cursor; clients receive `StreamResponse` frames
(`statusUpdate`, `artifactUpdate`, `message`), not `ExecutionEvent` objects.

## Execution ownership

By default a task worker (or the host process) owns execution: the streaming
handlers submit the task and then tail the persisted event history. No driver
is required for the common case.

An optional in-process driver can start execution for a streaming-submitted
task:

```php
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;
use A2aForge\Mezzio\StreamingTaskDriverInterface;

final class InProcessDriver implements StreamingTaskDriverInterface
{
    public function drive(
        TaskExecutionService $service,
        TaskRecord $record,
        ExecutionRequest $request,
    ): void {
        // Arrange execution through the service; the driver never owns the
        // task lifecycle. For a continued turn (existing task id + new
        // message) drive that turn so the new message is applied.
        $service->executeRecord($record);
    }
}
```

## Step 1: Wire the optional driver into AgentServer

```php
use A2aForge\Mezzio\AgentServer;

$server = AgentServer::create(
    config: ServerConfig::fromArray($config),
    executor: $executor,
    cardProvider: $cardProvider,
    tasks: $store,
    responses: $responseFactory,
    streams: $streamFactory,
    streamingDriver: new InProcessDriver(),
);
```

Omit `streamingDriver` to use the default worker-owned topology.
Continued-task streaming (existing task id + new message) requires a driver;
without one the handlers return UnsupportedOperation instead of tailing a
task nobody executes.

## Step 2: Client consumes SSE frames

Clients connect to the streaming endpoint and receive one SSE `data:` frame
per `StreamResponse`:

- `{"task": ...}` — the snapshot (first frame)
- `{"statusUpdate": ...}` — state transitions
- `{"artifactUpdate": ...}` — agent text rendered as an artifact
  (`artifactId` = task id, `name` = "assistant", concatenated text,
  `lastChunk: true`) and explicit artifacts
- `{"message": ...}` — non-text messages (data/file parts) pass through as
  conversational messages

Empty text-only messages are dropped, and diagnostics never reach the client.

## Cursor-tail delivery

A stream joins at the current task snapshot plus the task's database cursor,
then tails new events. Events that arrived before the join are not replayed,
and there is no SSE `id:`/`Last-Event-ID` replay contract — a reconnect
establishes a fresh snapshot. `SubscribeToTask` rejects terminal tasks with
UnsupportedOperation; terminal streams drain unread events before EOF.

## Streaming limitation

Agent text rendered during streaming is delivered as `artifactUpdate` frames
rather than conversational `message` frames. Universal conversational streaming
interop is a deferred extension point. gRPC streaming is not implemented.

## Related documentation

- [Streaming Concepts](../concepts/streaming.md) — frame mapping and cursor-tail semantics
- [a2a-forge/core](../packages/core.md) — StreamingA2aClientInterface, ExecutionEvent
- [a2a-forge/mezzio](../packages/mezzio.md) — AgentServer with streamingDriver parameter
- [a2a-forge/client](../packages/client.md) — protocol client for consuming streaming events