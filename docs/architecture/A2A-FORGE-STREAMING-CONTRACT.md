# A2A Forge — Streaming Contract

This page documents the exact streaming behavior implemented in P1/P1.8:
what the server sends, what the clients consume, how capability
advertisement relates to actual server support, and where authorization
sits. It is the single source of truth; the package READMEs link to it
instead of repeating this material.

**Scope:** `a2a-forge/core`, `a2a-forge/mezzio`, `a2a-forge/client`,
`a2a-forge/client-http`, `a2a-forge/storage-sqlite`.

## Transport model

- Both bindings (HTTP+JSON `POST /a2a/message:stream` and JSON-RPC
  `SendStreamingMessage`) deliver frames as SSE:
  `Content-Type: text/event-stream; charset=utf-8`,
  `Cache-Control: no-cache`, `X-Accel-Buffering: no`, `Connection: keep-alive`,
  `A2A-Version: 1.0`.
- REST SSE: each `data:` payload is one bare `StreamResponse`.
- JSON-RPC SSE: each `data:` payload is one JSON-RPC 2.0 response whose
  `result` is one `StreamResponse`, preserving the request `id`.
- The body is a lazy PSR-7 stream: at most one generator pull per `read()`
  when the buffer is empty, short reads sliced, no advancement past an
  unreturned chunk, and EOF peeking after the last returned chunk so the
  stock emitter cannot append a trailing empty write.

## Message translation contract (P1.8, F-01)

A native execution event renders as exactly one frame, or none:

| Event type | Frame produced | Notes |
|---|---|---|
| State change (`Working`, `Completed`, `Failed`, `Canceled`) | `statusUpdate` | Carries `taskId`, `contextId`, `state`; the typed model intentionally omits the non-spec `final` flag (spec 4.2.1) — the terminal state is conveyed by the status itself. |
| `Message`, all-text parts | `artifactUpdate` | Concatenated text in the `assistant` artifact. Preserves existing blocking-path behavior (agent text is the `result` artifact). Empty text → no frame. |
| `Message`, any file/data part (incl. mixed) | `message` | Every part preserved verbatim (text, file, data). Role mapped: agent → `ROLE_AGENT`, anything else → `ROLE_USER`. `taskId` and non-empty metadata carried. Nothing is extracted or re-wrapped. |
| `Message`, no parts | none | Nothing meaningful to preserve. |
| `ArtifactUpdate` | `artifactUpdate` | `append` only when the event is an append chunk; `lastChunk` is the event's explicit flag when set, otherwise derived as `!append` (a complete artifact is its own last chunk). |
| `Diagnostic` | none | Diagnostics never reach the wire; they only advance the database cursor. |

**Compatibility implication:** text-bearing agent messages continue to
arrive as `artifactUpdate` frames — exactly as the buffered binding's
`result` artifact does, and exactly as `ExecutionResult::text()` expects.
A strict receiver that expects conversational agent messages as `message`
frames will not see them here. Forge does **not** claim universal A2A
streaming interop for conversational messages; hosts that need message
frames for agent text should treat this mapping as a known, documented
limitation rather than a bug.

## Task lifecycle and cursor semantics

- **Snapshot/cursor:** the database-sequence cursor (per-task, gap-free)
  is distinct from the execution-event sequence (per-execution, may have
  gaps). The cursor is internal and is never serialized onto the wire
  (no SSE `id:` field, no `Last-Event-ID` replay contract).
- **Fresh send:** initial Submitted task frame, then tail/replay from
  cursor 0 — replay and live tail share one code path.
- **Idempotent send** (message id already known): snapshot-join at the
  current cursor; no orphan task is created.
- **Continued send** (known task id, new message): requires a
  `StreamingTaskDriverInterface` (or an external task worker owning
  continued turns); without one the request is rejected with
  `unsupportedOperation` (`-32004`).
- **Subscribe** (`POST /tasks/{id}:subscribe` / `SubscribeToTask`):
  snapshot-join at the current cursor; first frame is the current task
  snapshot. Terminal tasks are rejected with
  `unsupportedOperation` (`-32004`) **before** any stream is created;
  missing tasks emit `taskNotFound` (`-32001`). GET is not a defined binding
  and returns 405 `unsupportedOperation`.
- **Reconnect:** there is no cursor replay and no `Last-Event-ID`/SSE `id:`
  replay contract. A reconnecting subscriber starts a fresh subscribe, which
  snapshot-joins at the current cursor; it receives everything after that
  cursor and nothing before it.
- **Terminal handling:** the stream closes only when a terminal snapshot
  is observed and all events through its cursor are drained (empty page
  + terminal snapshot = drained).
- **Disconnect:** never cancels the underlying task. Generic detection
  uses `connection_aborted()`; under Swoole a departed subscriber may
  keep polling until the task is terminal or the max lifetime elapses
  (no client-connected signal reaches the PSR-7 stream).
- **Task disappearance mid-stream:** if the task is deleted or purged
  while polling, either cursor read may report `TASK_NOT_FOUND`; the
  stream ends quietly after the frames already delivered — no exception
  reaches the HTTP response.

## Stream lifetime

`stream_max_lifetime_seconds` (default `0` = unlimited) is a **hard upper
bound checked on every iteration, busy and idle alike**. When it fires,
the stream ends immediately: frames already yielded stand, any unfetched
backlog is dropped, and terminal drain is not completed. It is not
merely an idle-poll timeout.

## Security and authorization (F-02)

**Forge performs no authorization.** Possession of a task ID grants
access to its stream — a task ID is not a secret and is not a sufficient
access credential. Authorization is the host's responsibility, enforced
by **Mezzio middleware placed before the protocol handlers in the
pipeline**. Both bindings go through the same pipeline, so one
middleware covers REST `message:stream` + `tasks/:id:subscribe` and
JSON-RPC `SendStreamingMessage` + `SubscribeToTask` alike.

- **Allowed:** the handler runs normally; the stream starts.
- **Denied:** the middleware returns a response (e.g. 403) directly;
  the handler never runs, so no task state, artifact, event history, or
  even task existence leaks.
- **Non-streaming routes** (`SendMessage`, `GetTask`, …) are unaffected
  by a streaming-scoped gate.

**Compatibility policy:** deploying without an authorization integration
changes nothing — the handlers behave exactly as before P1.9. Hosts opt
in by adding middleware; see the integration example below. CORE
introduces no authentication or authorization dependency, and no
framework-specific security abstraction.

## Capability advertisement

- `AgentCardData.capabilities.streaming` defaults to `false`; remote-card
  parsing in `a2a-forge/client` defaults to `false`. Streaming remains
  disabled by default — a host must explicitly enable it.
- `TaskStreamingService::isAvailable()` reports whether the configured
  store can serve cursor reads (true when the store implements
  `TaskEventCursorReaderInterface`, e.g. `InMemoryTaskStore` or
  `storage-sqlite`). Advertise `capabilities.streaming: true` **only**
  when a cursor-reading store is configured — capability advertisement
  must match actual server execution support.
- The A2A v1.0 card has a single `streaming` boolean; there is no
  separate "continued-task" flag. Advertising `streaming: true`
  additionally asserts that continued-task turns are served somehow:
  either a configured `StreamingTaskDriverInterface` or an external task
  worker draining the same store. Without either, continued-task
  streaming returns `unsupportedOperation`.

## Operational requirements

- Swoole hosts serving concurrent subscribers **must** run with
  coroutine mode enabled; coroutine-off serializes streams (a subscriber
  queued behind a terminal stream receives `unsupportedOperation`).
- Coroutine-aware waiting feature-detects `Swoole\Coroutine` and falls
  back to `usleep()`; the mezzio package has no hard ext-swoole
  requirement.
- `packages/mezzio` has no hard ext-swoole, Mezzio-authentication, or
  ACL dependency; CORE remains free of framework, PSR, HTTP, persistence,
  and LLM dependencies.

## Known limitations

- Agent text is `artifactUpdate`, not `message` frames (see table above)
  — not universal interop for strict conversational receivers.
- `statusUpdate` frames carry no status message (no producer emits one).
- Idle polls do not hydrate full task histories (P1.8; cursor reads are
  lightweight), but snapshot reads deliberately return a record without
  history — consumers must not rely on `TaskSnapshot->history`.
- File/data message support requires the producer to persist full
  messages; legacy text-only rows still recover as text messages.

## Mezzio integration example

```php
<?php

declare(strict_types=1);

use A2aForge\Core\TaskStoreInterface;
use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\ServerConfig;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use Laminas\Stratigility\MiddlewarePipe;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

$config = ServerConfig::fromArray([
    'agent_id'                       => 'my-agent',
    'base_url'                       => 'https://example.org',
    'stream_max_lifetime_seconds'    => 300,
]);

$server = AgentServer::create(
    $config,
    $executor,   // host-supplied A2aForge\Core\AgentExecutorInterface
    $cardProvider, // host-supplied A2aForge\Core\AgentCardProviderInterface
    $taskStore,  // must implement TaskEventCursorReaderInterface for streaming
    new ResponseFactory(),
    new StreamFactory(),
    // streaming driver optional: required only for continued-task sends
    $streamingDriver ?? null,
);

// Host authorization middleware: gate streaming operations only.
$authMiddleware = new class implements MiddlewareInterface {
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        if (
            $path === '/a2a/message:stream'
            || str_ends_with($path, ':subscribe')
            || ($path === '/a2a' && $this->isStreamingMethod($request))
        ) {
            if (! $this->principalMayStream($request)) {
                return new \Laminas\Diactoros\Response\JsonResponse(
                    ['error' => 'unauthorized', 'reason' => 'UNAUTHORIZED'],
                    403,
                );
            }
        }

        return $handler->handle($request);
    }

    private function isStreamingMethod(ServerRequestInterface $request): bool { /* decode body, check method */ return false; }

    private function principalMayStream(ServerRequestInterface $request): bool { /* host decision */ return true; }
};

$app = new \Mezzio\Application(...);
$app->pipe($authMiddleware);        // before routing: no task data leaks on denial
$app->pipeRoutingMiddleware();
$app->pipeDispatchMiddleware();

$server->registerRoutes($app);
```

## Related

- `docs/architecture/A2A-FORGE-P1-STREAMING-INDEPENDENT-AUDIT.md` — independent audit (findings F-01…F-14, all resolved conditions noted).
- `docs/architecture/A2A-FORGE-P1-PRODUCTION-STREAMING-REPORT.md` — P1 delivery report.
- `docs/architecture/A2A-FORGE-G1-STREAMING-PROOF-REPORT.md` — G1 socket proof (historical, relocated spike evidence).
