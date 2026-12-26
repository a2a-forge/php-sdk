# Streaming

A2A Forge supports two streaming modes:

1. HTTP+JSON `POST /message:stream` — SSE frames carrying bare `StreamResponse`
2. JSON-RPC `SendStreamingMessage` over SSE — JSON-RPC envelopes carrying one
   `StreamResponse` per frame

Both tail the persisted execution history. Each stream sends the task snapshot
as the first frame, then events after the task's database cursor.

## Execution ownership and the optional driver

Execution is owned by the task worker (or the host process) by default. The
optional `A2aForge\Mezzio\StreamingTaskDriverInterface` lets a host start
execution in-process for a streaming-submitted task:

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
        $service->executeRecord($record);
    }
}
```

It never becomes a second lifecycle owner, and subscriber disconnects never
reach it. Continued-task streaming requires a driver; without one the handlers
return UnsupportedOperation.

## Frame mapping

Execution events are translated to wire frames as follows:

| Execution event | Frame |
|---|---|
| State, Working, Completed, Failed, Canceled | `statusUpdate` with the new state |
| Message with only text parts | `artifactUpdate` (`artifactId` = task id, `name` = "assistant", concatenated text, `lastChunk: true`) |
| Message with any non-text part | `message` with the original message |
| Empty text-only message | dropped |
| Diagnostic/unknown | dropped (still advances the cursor) |

## Cursor-tail delivery

Each stream joins at the current task snapshot plus the database cursor and
tails new events; prior events are not replayed. There is no SSE `id:` field
or `Last-Event-ID` replay contract — a reconnect establishes a fresh snapshot.
Terminal tasks are rejected with UnsupportedOperation for `SubscribeToTask`,
and terminal streams drain unread events before EOF.

## Streaming interop limitation

Agent text rendered during streaming is delivered as `artifactUpdate` frames
rather than conversational `message` frames. This is a documented limitation —
universal streaming interop for conversational message frames is a deferred
extension point. gRPC streaming is not implemented.

## Related documentation

- [a2a-forge/core](../packages/core.md) — StreamingA2aClientInterface, ExecutionEvent
- [a2a-forge/mezzio](../packages/mezzio.md) — AgentServer with streamingDriver parameter
- [Streaming Guide](../guides/streaming.md) — wiring the optional driver and consuming frames
- [Errors and Validation](errors-and-validation.md) — sink failure errors

## Example

```php
$driver = new class implements StreamingTaskDriverInterface {
    public function drive(
        TaskExecutionService $service,
        TaskRecord $record,
        ExecutionRequest $request,
    ): void {
        $service->executeRecord($record);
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