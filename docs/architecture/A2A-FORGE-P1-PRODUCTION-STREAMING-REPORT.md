# A2A Forge P1 — Production Streaming Implementation Report

**Architecture:** persisted cursor-tail (Option A), as validated by G1.
**Status:** complete — all stages P1.0–P1.7 landed with test evidence (§5–§8).

Evidence labels: **Verified** / **Implemented, not verified** / **Blocked** /
**Not executed** / **Pre-existing**.

---

## 1. Executive summary

P1 implemented production A2A streaming in Forge end-to-end: server-side
cursor-tail SSE for both bindings (`SendStreamingMessage`,
`SubscribeToTask`), a streaming HTTP transport + bounded SSE parser in
`client-http`, public streaming/subscription clients in `client`, and the
honest capability default (`streaming=false` unless a host opts in).
Execution ownership stays with `TaskExecutionService`: handlers submit and
tail persisted events; hosts run a `TaskWorker` (default) or inject a
`StreamingTaskDriverInterface`. No Mona runtime code was changed (one
Mona test expectation updated for the 9→10 route table; see §10).

**Verified on real sockets with the production handlers and production
clients** (`integration/p1-validation/`, paced executor, 500 ms ticks):
first event at 109–122 ms, last event at 2104–2153 ms across Swoole
(coroutine on/off), both bindings, and the `php -S` fallback; two
concurrent subscribers on one task both completed with a 2053–2054 ms
pair wall-clock (no serialization) under Swoole coroutine mode; terminal
and missing-task subscriptions return `UNSUPPORTED_OPERATION` /
`TASK_NOT_FOUND` protocol errors (including the JSON-RPC HTTP-200 error
envelope). Full regressions green: Forge 591 tests, Mona a2a-module 231,
two-agent harness 15/15. Two real defects were found and fixed during
validation: JSON-RPC protocol errors on HTTP 200 must be read as protocol
errors by streaming clients, and socket-transport reads must be small
(64 B) or Guzzle's stream fills block until EOF and burst-deliver frames.

**Final verdict: GO WITH CONDITIONS** — conditions are host-side follow-ups
(Mona opt-in wiring, driver for continued tasks, documented Swoole
disconnect-detection limit, Forge publishing decision), not Forge defects.
Every P1.1–P1.7 gate passed; details in §5–§11.

## 2. Git baseline (all three repositories, 2026-12-14, P1 start)

| Repo | Branch | HEAD | Status at P1 start |
|------|--------|------|--------------------|
| Mona root `/Users/angelobono/Projekte/mona` | `main` | `988952ba1d22be8fa91e70fa95a4c3f6aa3aae90` | ` ? a2a-forge` (gitlink + untracked G1 report inside); nothing staged |
| Mona agent `/Users/angelobono/Projekte/mona/agent` | `main` | `b84f02101b365a11c1c878f127a6f7ecd6c97486` | clean |
| A2A Forge `/Users/angelobono/Projekte/mona/a2a-forge` | `main` | `b08d3d31a7db75565257769ef2aaf7b41b078b95` | `?? docs/architecture/A2A-FORGE-G1-STREAMING-PROOF-REPORT.md` only; nothing staged |

Recent relevant Forge commits: `b08d3d3` (S0: downstream sink isolation +
`TaskEventCursorReaderInterface`), `9a29726` (logo), `6044499` (E6.5 client
docs), `21aef58` (two-agent harness), `468d92` (client package extraction).
No overlapping uncommitted work in Forge; no other agent activity observed
in affected directories (board checked at start). The G1 spike lives at
`mona/integration/a2a-forge/g1-spike/` and is not modified by P1.

## 3. Existing architecture inspected

- **CORE** (`a2a-forge/core`, PSR-free): `TaskExecutionService`
  (submit/run/executeRecord lifecycle owner), S0 cursor reader
  (`TaskEventCursorReaderInterface`, `TaskEventPage`, `TaskSnapshot`),
  `AgentCardData` (default `streaming=true` — **Pre-existing** over-advertise,
  fixed in P1.6), `StreamingA2aClientInterface` (existing optional sink-style
  contract, no implementations), error model (`A2aError`: TaskNotFound
  `-32001`, UnsupportedOperation `-32004`, etc.).
- **storage-sqlite**: `SqliteTaskStore` implements the cursor reader with
  transactional snapshot consistency.
- **mezzio**: `RestHandler`/`JsonRpcHandler` currently render streaming
  *buffered* (REST: collects all frames via sink then one string body;
  JSON-RPC: single `result.stream` array — wrong streaming shape, replaced
  in P1.2/P1.3). `AgentServer` composition root, `ServerConfig` typed
  config, `A2aRouteRegistrar` (9 routes; REST subscribe route missing),
  `StreamFrameTranslator` (one frame per persisted event, diagnostic →
  dropped, terminal `final:true` exactly once via Completed/Failed/Canceled).
- **client-http**: `GuzzleBoundedHttpClient` materialises bodies (bounded
  copy loop) — unsuitable for streaming; a sibling streaming transport is
  added in P1.4. `LocalServerTransportTest` provides the real-socket test
  precedent.
- **client**: `JsonRpcA2aClient` (blocking only, lossless state mapping,
  transport-failure-as-result semantics) — preserved untouched; streaming
  clients are separate classes in P1.5.

Protocol facts verified against `a2a.proto` v1.0.0 (fetched 2026-12-14):
`SendStreamingMessage` = `POST /message:stream` (REST) / JSON-RPC method;
`SubscribeToTask` = `GET /tasks/{id=*}:subscribe` (REST) / JSON-RPC method,
first frame MUST be the current Task, and *"Returns
UnsupportedOperationError if the task is already in a terminal state"*.
`StreamResponse` is a one-of task/message/statusUpdate/artifactUpdate.

## 4. Design decisions

### 4.1 Execution ownership (§3.1)

Task lifecycle stays with `TaskExecutionService`; streaming handlers never
execute inline by default and never cancel work on disconnect.

- **Fresh task:** handler calls `submit()` only. Execution is owned by the
  host's `TaskWorker` process (existing topology). Hosts without a worker
  process may inject a `StreamingTaskDriverInterface` (composition-time,
  `AgentServer::create`) — e.g. a Swoole coroutine spawner or a synchronous
  test/dev driver — which the handler invokes after submit. Default
  (no driver): external worker required, documented.
- **Idempotent retry** (same message id): handler streams the existing
  record via snapshot-join; execution ownership unchanged.
- **Continued task** (existing task id + new message): requires a driver
  (inline/coroutine `run()` semantics handle the turn transition);
  without one the handler returns UnsupportedOperation rather than
  silently tailing a task nobody will execute. **Documented limitation.**

### 4.2 Snapshot, cursor, replay (§3.2, §3.3)

Join points are consistent by construction — `snapshotWithCursor()` returns
record+database-cursor atomically, so no event can fall between snapshot
and tail start (G1/Track P §9). Database cursor only; never
`ExecutionEvent::$sequence`; never exposed on the wire (no spike cursor
comments in production).

| Case | Behaviour |
|------|-----------|
| Fresh SendStreamingMessage | Initial frame `initialTask(Submitted)`, tail from cursor 0 (full replay of this task's events, then live) |
| SubscribeToTask (any non-terminal) | Initial frame = snapshot Task at join cursor; tail `eventsAfter(cursor)` — pre-join history represented by the snapshot (spec §3.1.6/§3.7 model), nothing after the join cursor lost or duplicated |
| SubscribeToTask on terminal task | `UnsupportedOperationError` (`-32004`) before any SSE |
| SubscribeToTask / continued on missing task | `TaskNotFoundError` (`-32001`) |
| Continued SendStreamingMessage | Snapshot captured pre-turn; initial frame = that snapshot; tail from captured cursor (pre-turn history not replayed) |
| Idempotent SendStreamingMessage, terminal | Initial snapshot frame, immediate drain-close |
| Diagnostic/unknown persisted rows | Skipped by translator, still advance the cursor (S0 contract) |
| Reconnect-after-disconnect | New stream = new join (subscribe) or fresh replay (fresh-send); no `Last-Event-ID` contract is invented |

Replay is therefore bounded by construction for subscribe (snapshot-first)
and by task size for fresh sends; page size (default 100) and poll interval
(default 100 ms) are `ServerConfig` tunables. No produced-after-join event
is ever truncated.

### 4.3 Termination (§3.5)

Loop: read page → emit frames → if the page examined no new rows, take a
fresh snapshot; close only when snapshot is terminal **and** its cursor is
≤ our cursor (drained). Never close on terminal snapshot alone while
unread persisted events remain. Optional max stream lifetime
(`stream_max_lifetime_seconds`, default 0 = unlimited) closes the stream
after the bound. Missing-task mid-stream (`eventsAfter` throws
TaskNotFound) ends the generator; other persistence failures propagate out
of the stream read (never swallowed).

### 4.4 Disconnect, backpressure, waiting (§3.6, §4.3)

- Poll pause is coroutine-aware without a Swoole dependency: if a Swoole
  coroutine context is active (`Swoole\Coroutine::getCid() > 0` via
  `class_exists` feature detection — mezzio package gains **no** ext-swoole
  requirement), `Coroutine::sleep`; otherwise `usleep`. Runtime
  requirements (server `enable_coroutine` + runtime hooks) are documented
  and validated by the real-runtime test; without coroutines, one stream
  pins one worker (documented, measured in G1).
- Disconnect detection: the generator checks `connection_aborted()` each
  poll iteration (effective on `php -S`/FPM SAPIs; inert under Swoole).
  Under Swoole the PSR-7 emitter exposes no client-connected signal to the
  stream, so a dead subscriber's generator may keep polling until the
  task terminates or max-lifetime expires — it occupies a *coroutine*, not
  the worker, and never affects execution or other subscribers. This
  limitation is documented, not claimed away (G1 §11 evidence).
- Backpressure: frames are pulled one chunk per emitter `read()`; a slow
  client throttles the emitter loop, and the generator only advances when
  read — buffering is bounded by one page.

### 4.5 Lazy stream + empty-write (§4.1, §4.2)

Production `LazySseStream` (mezzio pkg) implements the G1-corrected
semantics — one generator pull per `read()`, no greedy fill, no advance
past an unreturned chunk — plus **EOF peeking**: `eof()` pulls when the
buffer is empty, so after the terminal chunk is consumed the next `eof()`
advances the (returning) generator and reports EOF *before* the emitter
can call `write('')`. The G1 `write('')` warning is thereby resolved
inside the stream (no emitter fork); verified by absence of warnings in
the real Swoole run (§13).

### 4.6 Client (§6)

- client-http: separate `StreamingHttpTransportInterface` over Guzzle
  `'stream' => true`; `StreamedHttpResponse::chunks()` yields raw bytes as
  they arrive; `close()` releases the connection. Idle timeout via
  Guzzle `read_timeout`, overall via `timeout` option + deadline checks
  between reads. Bounded `SseParser` (default 1 MiB/frame) in client-http;
  JSON-RPC unwrapping + event decoding in client.
- client: `StreamingJsonRpcA2aClient` and `RestStreamingA2aClient`
  implementing CORE's existing `StreamingA2aClientInterface` plus new
  `TaskSubscriptionClientInterface`. Sink-driven (consistent with the
  existing CORE streaming contract); cancellation = sink
  `isCancelRequested()` checked between frames (closes transport, returns
  last result) — client-side unsubscribe only, never a remote cancel.
  Blocking `JsonRpcA2aClient` untouched.

### 4.7 Capability (§7)

`AgentCardData` default becomes `streaming=false`. Hosts opt in explicitly
only when their deployment actually runs streaming (cursor-reader store +
worker/driver + coroutine-capable runtime). Mona cards untouched (already
`false`).

---

## 5. Implementation stages and evidence

### P1.1 Server foundation — Verified

- `packages/mezzio/src/Stream/LazySseStream.php`: unknown-size,
  non-seekable lazy PSR-7 stream; pulls at most one generator chunk per
  `read()`, never advances past an unreturned chunk, EOF-peeks when empty
  (no trailing `write('')` from the stock emitter).
- `packages/mezzio/src/Stream/TaskEventStreamFactory.php`: cursor-tail
  generator over S0 `eventsAfter()`/`snapshotWithCursor()`; diagnostic
  rows advance the cursor without frames; closes only on terminal
  snapshot with drained cursor; coroutine-aware poll sleep
  (`Swoole\Coroutine` feature-detected, no hard dependency);
  `connection_aborted()` checks; `stream_max_lifetime_seconds` bound.
- `packages/mezzio/src/Stream/TaskStreamingService.php`: one join
  implementation for fresh / idempotent / continued / subscribe —
  cursor-reader availability checked **before** submit (no orphan task);
  continued task without driver → UnsupportedOperation; terminal
  continued → final snapshot only.
- `packages/mezzio/src/StreamingTaskDriverInterface.php`: optional
  host driver contract (composition-time).
- `ServerConfig`: `stream_poll_interval_ms` (100), `stream_page_size`
  (100), `stream_max_lifetime_seconds` (0 = unlimited), validated
  non-negative.
- Tests: `LazySseStreamTest`, `TaskEventStreamFactoryTest` (+ ServerConfig
  coverage) green.

### P1.2 REST streaming — Verified

`RestHandler`: constructor takes cursor reader (auto-detected from the
store), optional driver, poll/page/max-lifetime (from `ServerConfig` via
`AgentServer`). `POST /a2a/message:stream` returns lazy SSE with bare
`StreamResponse` frames; `GET /a2a/tasks/{id}:subscribe` added (route
`.task.subscribe`, registered before `/tasks/{id}`; the reserved
push-notification `POST /tasks` name retained). Old buffered collector
removed. `AgentServer::create()`/`fromContainer()` resolve an optional
`StreamingTaskDriverInterface` service (mistyped service fails loudly).

### P1.3 JSON-RPC streaming/subscribe — Verified

`JsonRpcHandler`: `SendStreamingMessage` emits one JSON-RPC envelope per
SSE frame preserving the request id (string ids included), `result` is a
single `StreamResponse` (old `result.stream` array shape removed);
`SubscribeToTask` dispatched, missing/non-string `id` → `-32602`.
Terminal subscribe → `-32004` before SSE; missing task → `-32001`.

### P1.4 client-http streaming transport — Verified

- `StreamingHttpTransportInterface`, `GuzzleStreamingHttpTransport`
  (`wrap()` only for real Guzzle clients; `STREAM`, no redirects, no
  HTTP-error throwing, idle = `READ_TIMEOUT`, overall = `TIMEOUT`,
  connect capped at 5 s), `StreamedHttpResponse` (incremental `chunks()`,
  overall-deadline checks, `close()`), `StreamTransportException`.
- `SseParser`: incremental byte-oriented parser (LF/CRLF, comments,
  multi-line `data`, `event`/`id`, UTF-8 split-safe), 1 MiB frame bound
  (`SseFrameTooLargeException`), unterminated-EOF detection.
- **Read-size finding (validation §7):** `chunks()` reads 64 B, not
  8192 B. Guzzle's StreamHandler bodies fill the requested count before
  returning, so large reads burst-deliver at EOF over real sockets;
  64 B grains keep per-frame latency at millisecond scale for the
  incremental parser consumers.
- Tests: `SseParserTest`, `GuzzleStreamingHttpTransportTest` against the
  loopback server (`/sse-ticks`, `/sse-stall`) — 64 tests green.

### P1.5 Public streaming clients — Verified

- CORE: new `TaskSubscriptionClientInterface` (subscribe by task id,
  snapshot-first, never creates work).
- `packages/client/src/StreamFrameDecoder.php`: frames → CORE events +
  accumulated `ExecutionResult` (task snapshot replaces result; status →
  StateChanged; artifact → ArtifactUpdate with append-merge /
  replace semantics; artifact text derives one message per current
  artifact at result-build time, so append chunks merge into one text;
  F-A9 lossless state mapping identical to the blocking client).
- `AbstractStreamingA2aClient` (+ `RemoteStreamErrorException` internal):
  shared consumption — sink-cancel closes transport and returns
  still-running metadata; terminal frame stops consumption; EOF without
  terminal is still-running (never fabricated failure); transport/parse/
  invalid failures become categorized `Failed` results in the blocking
  client's metadata vocabulary; **protocol error bodies are honored on
  any status** (JSON-RPC errors are HTTP 200 envelopes — found in §7).
  Idle timeout = `transportTimeoutSeconds`; no overall deadline.
- `StreamingJsonRpcA2aClient` (`SendStreamingMessage`/`SubscribeToTask`,
  per-frame envelopes, tolerant bare-frame fallback) and
  `RestStreamingA2aClient` (`/message:stream`, `/tasks/{id}:subscribe`
  appended to the configured endpoint; bare frames; google.rpc error
  bodies). Blocking `JsonRpcA2aClient` untouched.
- Tests: `StreamingClientsTest` (17 tests) — pacing-independent decoding,
  append/replace artifacts, cancel → still-running + transport closed,
  unknown-state lossy mapping, mid-stream protocol errors, HTTP-200
  error envelopes (JSON-RPC) and google.rpc bodies (REST), non-SSE and
  non-JSON failures, timeout categorization, request-shape assertions
  (method, paths, headers, timeouts wired idle=7.0 s/overall=null in the
  fixture config). Full client suite: 82 tests green.

### P1.6 Capability honesty + real-socket validation — Verified

- `AgentCardData` default capabilities now
  `streaming=false` (was `true`); `AgentCardDiscovery` parser default
  aligned (absent capability = not advertised, per spec default).
  Explicit host opt-in (`streaming=true`) still honored and asserted by
  new CORE tests (`defaultCardDoesNotAdvertiseStreaming`,
  `streamingCapabilityIsExplicitHostOptIn`) and the updated discovery
  defaults test. Mona cards set `streaming=false` explicitly — unaffected
  (runtime untouched).
- Socket validation harness `integration/p1-validation/` (production
  `AgentServer` composition + registrar routes, shared SQLite, separate
  paced worker process, production clients). Results in §7.

### P1.7 Regressions — Verified (§8)

Forge package suites, Mona a2a-module suite, two-agent harness, and
three-repo git-state verification (§9).

---

## 6. Wire behaviour summary

| Surface | Behaviour |
|---|---|
| REST `POST /a2a/message:stream` | SSE, bare `StreamResponse` per `data:`; first frame Submitted task, then tail from cursor 0 |
| REST `GET /a2a/tasks/{id}:subscribe` | SSE, first frame current snapshot, tail after snapshot cursor; terminal → HTTP 405 google.rpc `UNSUPPORTED_OPERATION` (no SSE); missing → HTTP 404 `TASK_NOT_FOUND` |
| JSON-RPC `SendStreamingMessage` | SSE, one envelope per frame (request id preserved), `result` = one `StreamResponse` |
| JSON-RPC `SubscribeToTask` | Same envelope/framing; terminal → `-32004` (HTTP 200 envelope); missing → `-32001`; bad params → `-32602` |
| Continued task + new message (streaming) | Snapshot-join with driver; without driver → UnsupportedOperation, nothing created |
| Disconnect (client) | Server: never cancels the task; subscriber generator stops on `connection_aborted()` (non-Swoole) or polls to terminal/max-lifetime (Swoole, documented). Client: sink cancel closes transport only |

DB cursors never appear on the wire; no `Last-Event-ID` replay contract
is invented (reconnect = fresh subscribe snapshot-join).

---

## 7. Real-socket validation evidence (production handlers + clients)

Runner: `integration/p1-validation/run-validation.php` — per run a fresh
SQLite DB, paced executor (4 ticks × 500 ms ≈ 2.1 s task), worker process
+ HTTP process, production streaming clients with a timestamping sink.
Assertions per run: card served (+ harness opt-in `streaming=true`),
basic stream completes with final text, first sink event ≤ 1200 ms
(incremental, not buffered), last event ≥ 1500 ms (after paced runtime),
subscribe-terminal → `UNSUPPORTED_OPERATION`, subscribe-missing →
`TASK_NOT_FOUND`; concurrent runs add: two simultaneous subscribers on
one submitted task both complete and pair wall-clock < 3.8 s (serialized
would be ≥ ~4.2 s).

| Mode | Binding | Coroutine | Concurrent | Assertions | First event | Last event | Pair wall |
|------|---------|-----------|------------|------------|-------------|------------|-----------|
| swoole | jsonrpc | 1 | yes | 13/13 PASS | 109 ms | 2143 ms | 2054 ms |
| swoole | rest | 1 | yes | 13/13 PASS | 110 ms | 2153 ms | 2053 ms |
| swoole | jsonrpc | 0 | no | 9/9 PASS | 113 ms | 2104 ms | — |
| builtin (`php -S`) | rest | n/a | no | 9/9 PASS | 122 ms | 2110 ms | — |
| builtin (`php -S`) | jsonrpc | n/a | no | 9/9 PASS | 116 ms | 2107 ms | — |

Raw-socket cross-check (independent Python client): headers ~10 ms,
Working frame ~110 ms, tick frames every ~510 ms — server pacing is
real, not an artifact of the PHP client.

Defects found by this validation (both fixed in P1, with tests):

1. **JSON-RPC protocol errors on HTTP 200 were misclassified** as
   invalid-response by the new streaming clients (production handler
   answers `-32004`/`-32001` with HTTP 200 envelopes). Fix: non-SSE
   bodies on any status are first parsed for a protocol error (§5/P1.5).
2. **64 B transport reads.** `read(8192)` over Guzzle's StreamHandler
   socket body burst-delivered all frames at EOF (first event at
   2145 ms = last event). With 64 B reads: first event 109 ms. Fix in
   `StreamedHttpResponse::chunks()` with the rationale documented there.

Harness note (not a product defect): the stock emitter requires the
mezzio-swoole provider's `swoole-http-server.listeners` config to survive
merging; the harness initially clobbered it and got bare Swoole 500s.
`integration/p1-validation/ServerFactory.php` preserves provider config
(G1 semantics) and sets `static-files.document-root` explicitly.

---

## 8. Regression evidence

| Suite | Result |
|---|---|
| Forge CORE (`a2a-forge/tests`) | OK — 202 tests, 16474 assertions |
| Forge `packages/mezzio` | OK — 162 tests, 672 assertions |
| Forge `packages/storage-sqlite` | OK — 81 tests, 208 assertions |
| Forge `packages/client-http` | OK — 64 tests, 183 assertions |
| Forge `packages/client` | OK — 82 tests, 312 assertions |
| Two-agent harness (`integration/two-agent`) | OK — 15 tests, 43 assertions (blocking interop unchanged) |
| Mona agent `modules/a2a-module/tests` | OK — 231 tests, 2664 assertions (6 pre-existing PHPUnit mock notices in `CoordinatorThroughServiceTest`, unrelated) |

Mona-side change (test-only, §10): `A2aRouteRegistrarTest` mirrored the
Forge route table (9 routes); updated to 10 with the subscribe route.
No Mona runtime/config/Composer changes. Mona production cards remain
`streaming=false` (explicit), and Mona's blocking delegation path is
covered by the green a2a-module + harness runs above.

Pre-existing, unchanged: Psalm blocked by missing `packages/` dir in
`psalm.xml.dist:24` (noted before P1; not P1 scope).

---

## 9. Git state at completion (2026-12-14)

Nothing staged or committed by P1 in any repository. Forge HEAD is
unchanged from the §2 baseline (`b08d3d3`). Mona root and agent HEADs moved
during 2026-12-14 due to unrelated owner commits (software-specification
traceability work: root `920e7ce2`, agent `d01106c`) — P1 itself created
no commits anywhere:

| Repo | HEAD at completion | Status |
|------|--------------------|--------|
| Mona root | `920e7ce2` (owner commits during P1 day; P1 made none) | `M a2a-forge` (dirty submodule tree = P1 Forge changes), `M agent/.../A2aRouteRegistrarTest.php` (the §10 test update); nothing staged |
| Mona agent | `d01106c` (owner commits during P1 day; P1 made none) | `M modules/a2a-module/tests/DevFlowTests/A2a/Mezzio/A2aRouteRegistrarTest.php` only; nothing staged |
| A2A Forge | `b08d3d3` | P1 modifications + untracked P1 files (stream/, client-http streaming classes, client streaming classes, `integration/p1-validation/`, this report, G1 report); nothing staged |

The Mona root Forge submodule pointer was not moved. Working-tree
changes are ready for the owner to review and commit per repository.

---

## 10. Mona-side note (one test file)

`agent/modules/a2a-module/tests/DevFlowTests/A2a/Mezzio/A2aRouteRegistrarTest.php`
duplicates Forge's route-table contract (9 routes). P1 added the tenth
route (`GET /tasks/:id:subscribe`), so the mirrored expectations were
updated (count 10, subscribe entry, index shift for `:cancel`, method
renames Nine→Ten). Test-only; no Mona runtime behavior changes. Mona
deployments keep advertising `streaming=false` until a separate Mona
opt-in (card flip + worker/driver wiring) lands — out of P1 scope.
Related stale Mona follow-up: `KernelAgentCardProvider` comments state
no streaming client exists; the Forge clients now exist, so that comment
(and any future Mona streaming adoption) belongs to the Mona opt-in task.

## 11. Limitations and residual risks

1. **Host topology requirement.** Streaming submissions need execution:
   an external `TaskWorker` on the same store (default, validated) or an
   injected `StreamingTaskDriverInterface`. A deployment that neither
   runs a worker nor registers a driver will tail forever on fresh
   streams (until max-lifetime) — operators must wire one of the two.
2. **Continued-task streaming needs a driver.** Without one it returns
   UnsupportedOperation by design (no orphan execution semantics).
3. **Swoole disconnect detection.** No client-connected signal reaches
   the PSR-7 stream under mezzio-swoole; a departed subscriber's
   coroutine may poll until terminal/max-lifetime. Occupies a coroutine,
   never the worker; other subscribers unaffected (G1 evidence).
4. **Coroutine-off Swoole serializes streams** on a single worker
   (validated: single stream still paces correctly via the worker
   process; concurrency requires coroutine mode — documented in §4.4).
5. **Client idle timeout = `transportTimeoutSeconds`** (default 330 s).
   A peer pausing longer between frames surfaces as a categorized
   transport-timeout `Failed` result, not a hang — honest, but hosts
   with very long executor silences should raise the config.
6. **64 B read grain** in `StreamedHttpResponse`: per-frame latency is
   millisecond-scale for real SSE frames; a pathological byte-drip peer
   still completes frames correctly, just at 64 B granularity.
7. **Push notifications remain unsupported** (`-32003` behavior retained
   on the reserved `POST /tasks` route); out of P1 scope by decision.
8. **Forge publishing/split still OPEN** (pre-existing): Forge has no
   remotes/upstream and Mona consumes it via path repositories; owner
   decision pending, unchanged by P1. Local version overrides in
   consuming manifests must be removed at publication time.
9. Two-agent harness `AgentFactory` sets `streaming=true` explicitly
   (harness-local card from E6.5, predates P1); the harness itself uses
   the blocking client — left untouched per P1 constraints.

## 12. Follow-ups (post-P1, owner-paced)

1. Mona opt-in: flip Mona card `streaming` to `true` only where the
   deployment runs worker/driver + cursor-reader store; refresh the
   stale `KernelAgentCardProvider` comment; consider adopting
   `StreamingJsonRpcA2aClient` for coordinator delegation latency.
2. Optional: Swoole-aware disconnect signal if mezzio-swoole ever exposes
   one (PSR-7 stream `close()` notification) — revisit limitation §11.3.
3. Forge publication/split decision (§11.8) and version-tagging of the
   P1 change set once reviewed.
4. Psalm `packages/` path fix (pre-existing blocker) in a separate chore.

**Final verdict: GO WITH CONDITIONS** (conditions = §11 host-side items;
no Forge defects outstanding).
