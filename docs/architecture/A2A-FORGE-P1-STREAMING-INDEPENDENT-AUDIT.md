# A2A Forge P1 Production Streaming — Independent Audit

**Date:** 2026-12-14
**Type:** Read-only independent audit. No source file was modified, staged,
committed, or formatted by this audit. The only file created by this audit is
this report. Runtime evidence was produced under
`integration/p1-validation/run-data/` (gitignored) and `/tmp`.
**Runtime:** PHP 8.5.13 (NTS), Swoole 6.3.0.
**Scope:** Forge P1 streaming work on top of Forge `main` HEAD `b08d3d3`
(S0), verified against source, tests, live socket behaviour, and Git state.
Mona root and Mona agent were inspected read-only for boundary conformance.

---

## 1. Verdicts

| Question | Verdict |
|---|---|
| Forge streaming correctness | **PASS WITH CONDITIONS** |
| Forge package-release readiness | **NOT READY** (publishing/split still open; see §6) |
| Mona streaming-integration readiness | **NOT READY** (by design: Mona card still `streaming=false`; several integration decisions remain) |

No Critical or High findings. Two Medium correctness findings (F-01, F-02),
one Medium operational finding (F-03), one Medium security-model finding
(F-04). The conditions are documented in §7.

---

## 2. Method and evidence

- Full source read of the P1 surface: CORE cursor contracts, SQLite cursor
  reader, Mezzio stream factory/service/handlers/translator/config/routes,
  client-http streaming transport + SSE parser, public streaming clients +
  `StreamFrameDecoder`.
- Live socket reproduction with the production handlers and production
  streaming clients (`integration/p1-validation/run-validation.php`), both
  bindings, Swoole coroutine on/off, built-in PHP server fallback
  (§5). Unexecuted scenarios are labelled **Not executed**.
- Regression suites executed with `phpunit --do-not-cache-result` (§5.2).
- Git status re-verified at handoff in all three repositories (§8).

## 3. What was verified as correct

### 3.1 Cursor semantics (CORE + SQLite)

- `TaskEventCursorReaderInterface` cleanly separates the per-task database
  sequence (tail cursor) from `ExecutionEvent::$sequence` (in-memory
  sequence). Diagnostics occupy database-sequence positions and are skipped
  on read, never returned as events; the page cursor reports the last
  examined row including skipped diagnostics
  (`src/TaskEventPage.php`, `packages/storage-sqlite/src/SqliteTaskStore.php:441-482`).
- `eventsAfter()` is a true incremental query: `WHERE task_id = :task_id AND seq > :after ORDER BY seq ASC LIMIT :limit`
  (`SqliteTaskStore.php:446-453`). `snapshotWithCursor()` reads record +
  `MAX(seq)` in one read transaction (`:495-507`).
- `UNIQUE(task_id, seq)` index prevents duplicate cursor positions; WAL +
  `busy_timeout = 5000` + foreign keys on.
- The database cursor never leaks onto the wire: no SSE `id:` field is
  emitted anywhere in `packages/mezzio/src/Stream/`, and no
  `Last-Event-ID` replay contract is honoured or offered.

### 3.2 Server streaming (Mezzio)

- Fresh `SendStreamingMessage` / `POST /a2a/message:stream`: initial
  Submitted task frame, then cursor-tail replay from cursor 0. Idempotent
  send joins the existing task snapshot. `SubscribeToTask` joins at the
  current cursor; terminal tasks are rejected before SSE with
  `unsupportedOperation` `-32004`; unknown tasks get `taskNotFound`
  `-32001`.
- Cursor-reader availability is checked before submit (no orphan task when
  the store cannot stream). Continued-task streaming without a
  `StreamingTaskDriverInterface` returns UnsupportedOperation instead of
  executing inline.
- The stream closes only when a terminal snapshot is observed and all
  events through its cursor are drained (empty page + terminal snapshot).
- Disconnect never cancels the remote task: generic detection uses
  `connection_aborted()`; no CancelTask is ever sent by streaming code.
- `LazySseStream`: unknown size, at most one generator pull per `read()`
  when the buffer is empty, sliced short reads, EOF peeking after the last
  returned chunk (prevents a trailing empty `write('')` from the stock
  emitter).
- Coroutine-aware waiting feature-detects `Swoole\Coroutine` and falls back
  to `usleep()`; `packages/mezzio/composer.json` has no ext-swoole
  requirement.
- Framing is binding-correct: REST SSE `data:` is a bare `StreamResponse`;
  JSON-RPC SSE `data:` is a JSON-RPC response whose `result` is one
  `StreamResponse`, preserving the request id.
- Server config (`ServerConfig`): `stream_poll_interval_ms` (100),
  `stream_page_size` (100), `stream_max_lifetime_seconds` (0 = unlimited);
  zero poll/page values are rejected at config time.

### 3.3 Transport and SSE parser (client-http)

- `GuzzleStreamingHttpTransport`: `'stream' => true`, idle timeout →
  `read_timeout`, overall → `timeout` + between-read deadline checks,
  connect timeout capped at 5 s, redirects never followed, http(s) only,
  non-Guzzle direct construction fails explicitly via `::wrap()`
  feature-detection.
- `StreamTransportException` implements PSR-18 `ClientExceptionInterface`,
  so mid-stream read failures are classified by the clients instead of
  escaping (verified in source and by the dead-port runtime check, §5.1).
- 64-byte read grain in `StreamedHttpResponse::chunks()` is justified and
  documented (`StreamedHttpResponse.php:67-76`): Guzzle's StreamHandler
  treats `read($n)` as fill-$n-or-EOF over sockets, so large reads defeat
  streaming. Basis re-verified in the earlier audit segment (burst-at-8192
  vs paced-at-64 with raw-socket cross-check).
- `SseParser`: 1 MiB default frame cap, LF/CRLF, comments, multi-line
  `data:`, `event:`/`id:` handling, mandatory `finish()` at EOF,
  feed-after-finish throws.

### 3.4 Public clients (client package)

- Shared `AbstractStreamingA2aClient::consume()`: HTTP errors, mid-stream
  protocol errors, transport failures, and malformed frames all become
  `Failed` results with the blocking client's categorized metadata
  vocabulary. Remote outcomes never throw (except caller-side sink bugs,
  F-10). SSE-decoded frames today are a subset of the blocking client's
  honesty rules, including the HTTP-200 JSON-RPC error-envelope case
  (`errorBodyResult()` runs before SSE decoding for any non-SSE body, so a
  200-with-error-envelope keeps remote error code/reason metadata).
- Sink cancellation closes the transport and returns the last observed
  state with `a2a.still_running`; the remote task is never cancelled. A
  stream ending without a terminal frame is likewise still-running. A
  terminal frame takes precedence over a simultaneously requested cancel.
- `StreamFrameDecoder`: task frames update the snapshot only (no synthetic
  sink event); status/artifact/message frames become sink events;
  artifact append chunks merge by id, replacements supersede; unknown
  states use the blocking client's lossless F-A9 mapping (`Failed` +
  `a2a.state_unmapped` + raw state capped at 256 chars); unknown future
  frame kinds are ignored; an empty frame is an invalid response.
- Blocking clients (`JsonRpcA2aClient`) and the bounded transport are
  untouched by P1 (not in the modified-file list).

### 3.5 Capability default

- `src/AgentCardData.php` default `streaming => false`;
  `packages/client/src/AgentCardDiscovery.php:178` remote-card parse
  default `false`. Streaming is an explicit host opt-in everywhere.

## 4. Findings

Severity: Critical / High / Medium / Low / Informational.
"Blocking" refers to the verdict it blocks.

### F-01 — Medium — Translator cannot express artifact append; message frames are text-only (correctness, Interop)

`StreamFrameTranslator.php:35-59`:

- `Message` events become `artifactUpdate` frames **only** when the message
  has non-empty plain text. File-only or data-only messages are silently
  dropped from the stream (no `message` frame is ever emitted).
- `ArtifactUpdate` frames always carry `lastChunk=true` and never
  `append=true`, and CORE `ExecutionEvent` has no append/chunk concept at
  all. A producer emitting incremental chunks of one artifact therefore
  loses all but the last chunk — both for spec-conformant foreign peers
  (replace semantics) and for the Forge client itself (its decoder merges
  only on `append=true`).

Not blocking the internal Forge↔Forge path **if** producers emit complete
artifacts and text-only messages (the current harness/Mona executors do),
but it is a real interop loss against the A2A spec's streaming model.
Blocking for: unconditional "spec-conformant streaming" claims.
Recommendation: carry `append` (and message part fidelity) through the
CORE event or document the complete-artifact/text-only producer contract
in the package README and ADR.

### F-02 — Medium — No task ownership/authorization check on subscribe/stream (security model)

`TaskStreamingService` and both handlers resolve tasks purely by id; there
is no agent/context ownership check, and the Mezzio package performs no
authentication. Any caller who can reach the endpoint and knows (or
guesses) a task id receives its full event history. Task ids are UUIDs,
which limits guessing, but the security model is "possession of id =
read access".

This mirrors the pre-existing blocking handlers (GetTask etc.), so P1 does
 not regress the model — but streaming widens the exposure from
snapshot reads to live event tails, and subscribing reveals history from
cursor 0. Blocking for: any deployment that exposes the endpoint without
host-level authentication/authorization in front of it. Mona's ACL
middleware on the registrar prefix is the intended control there.
Recommendation: document explicitly that authentication/ownership are the
host's responsibility; consider an optional ownership predicate hook.

### F-03 — Medium — Idle polling hydrates full task history twice per poll (operational)

`SqliteTaskStore::eventsAfter()` calls `$this->get($taskId)` solely for
`contextId` (`:445`), and `snapshotWithCursor()` calls `get()` as its
record source (`:498`). `get()` → `toRecord()` hydrates the record **with
full history** (`:703`; `history()` itself warns "get() hydrates, and
hydration loads history", `:375`). The cursor query and `MAX(seq)` are
incremental, but every 100 ms poll per subscriber pays two full-history
hydrations (eventsAfter's get + snapshot's get) just to learn the context
id and the task state.

Correctness is unaffected; cost scales with history length × subscribers ×
10/s. Blocking for: long-running/high-volume tasks in production without
sizing headroom. Recommendation: lightweight record/state queries for the
cursor paths (contextId + state + MAX(seq) without history hydration).

### F-04 — Low — Max lifetime is only enforced on the idle path

`TaskEventStreamFactory` checks `stream_max_lifetime_seconds` only when a
page comes back empty. A busy stream (events arriving continuously) can
exceed the configured maximum indefinitely. Low because the default is
unlimited anyway and busy streams are normally short; document or check
lifetime on every iteration.

### F-05 — Low — `snapshotWithCursor()` not-found in the empty-page path is uncaught

Mid-stream, if the task row disappears (purge/admin delete), the terminal
check via `snapshotWithCursor()` propagates `A2aError` out of the
generator instead of ending the stream cleanly. The client sees a
transport failure rather than a protocol outcome. Low; consider treating
not-found during tail as stream end.

### F-06 — Low — Idempotent-send probe race

`TaskStreamingService` probes `findByMessageId()` before `submit()`; a
concurrent retry landing between probe and submit can take the
fresh-send path instead of the snapshot-join path. Low: the window is
small and the outcome is a duplicate execution, which the blocking path
shares.

### F-07 — Low — Continued-send detection catches submit errors broadly

Continued-task detection treats a submit `A2aError` as "continue existing
task" routing evidence, which can misroute unrelated submit failures.
Low; tighten by checking task existence before submit instead of catching.

### F-08 — Low — SSE parser spec edges

Bare-CR-only line endings unsupported; leading BOM unsupported; an empty
`data:` dispatches an empty-data event; a pending event-name/id-only frame
at EOF throws instead of being discarded. All Low: the Forge server never
emits these shapes, and foreign peers emitting them get an honest
invalid-response result rather than silent corruption.

### F-09 — Low — Decoder terminal-state edge semantics (foreign peers)

- A stream consisting only of a terminal `task` frame, then EOF, yields a
  terminal-state result carrying `a2a.still_running` metadata (decoder
  `terminal` is only set by `statusUpdate`).
- `statusUpdate` with `final=true` but a non-terminal state stops
  consumption and returns the non-terminal result **without**
  still-running metadata.
- Frames carrying multiple oneof keys are resolved first-match-wins
  silently.

Low: only reachable from non-conformant peers; Forge's own server always
closes via the terminal `statusUpdate` path.

### F-10 — Low — Caller-side exceptions escape `streamMessage()`

A throwing sink (`onEvent`) or an unexpected decoder `Error` propagates
out of `streamMessage()`/`subscribeToTask()`. The response is always
closed via `finally`, and remote outcomes still never throw — but the
interface docblock only declares `ClientExceptionInterface` for the
transport, and `InvalidArgumentException` from `sendStream()` (bad
timeout/scheme) also escapes uncaught. Contract/documentation mismatch,
Low.

### F-11 — Low — Overall-timeout misclassification (latent)

`StreamTransportException` for overall-deadline expiry ("exceeded its
overall time budget") does not match the timeout regex in
`classifyTransportError()`, so it would be categorized `connection`.
Unreachable through the public clients today (they pass
`overallTimeoutSeconds = null`), hence Low/latent.

### F-12 — Low — Direct handler construction with zero poll/page throws mid-stream

`ServerConfig` rejects zero poll/page at config time, but a handler
constructed directly with `0` throws `InvalidArgumentException` from
inside the stream generator on first use. Low; constructor-time validation
in the factory would fail fast.

### F-13 — Informational — Documentation and tooling gaps

- Forge `README.md` does not document the new streaming clients,
  transport, or server streaming config (one pre-existing passing mention
  of `StreamingA2aClientInterface` at line 27).
- The P1 report (`A2A-FORGE-P1-PRODUCTION-STREAMING-REPORT.md`) is
  incomplete: §1–4 written, client/socket-evidence/verdict sections
  pending at audit time.
- No `psalm.xml.dist` exists in the Forge repo (an earlier claim of a
  broken Psalm config does not match the current tree — the file is
  absent). `phpcs.xml.dist` exists but phpcs/phpstan/psalm are not in
  `require-dev` and not installed; lint/static analysis **Not executed**.
- `StreamFrameTranslator` docblock ("handlers buffer frames exactly as
  before") is stale relative to the streaming handlers.
- One PHPUnit deprecation notice appears in every suite (pre-existing,
  unrelated to P1).

### F-14 — Informational — Mona boundary note

The only Mona-side change attributable to P1 is the unstaged test update
`agent/modules/a2a-module/tests/DevFlowTests/A2a/Mezzio/A2aRouteRegistrarTest.php`
(9 → 10 routes, expectations updated). No Mona application code, handlers,
adapters, runtime config, or Composer manifests were modified. Mona's
agent card remains explicitly `'streaming' => false`
(`KernelAgentCardProvider.php:70`, `AgentCardFactory.php:109`). The
two-agent harness opt-in (`a2a-forge/integration/two-agent/src/AgentFactory.php:72`,
`'streaming' => true`) is Forge-side and intentionally untouched.

## 5. Runtime and regression evidence

### 5.1 Live socket reproduction (production handlers + production clients)

Paced executor: 4 ticks × 500 ms (~2.1 s tasks). Runner:
`integration/p1-validation/run-validation.php`.

| Run | Result | First event | Last event |
|---|---|---|---|
| Swoole JSON-RPC, coroutine on, concurrent | **13/13 PASS**, exit 0 | 110 ms | 2148 ms |
| Swoole REST, coroutine on, concurrent | **13/13 PASS**, exit 0 | 109 ms | 2144 ms |
| Swoole JSON-RPC, coroutine off, basic | **9/9 PASS**, exit 0 | 116 ms | 2108 ms |
| Swoole JSON-RPC, coroutine off, concurrent | 12/13, exit 1 (see below) | 112 ms | 2096 ms |
| Builtin `php -S` JSON-RPC, basic | **9/9 PASS**, exit 0 | 118 ms | 2102 ms |
| Builtin `php -S` REST, basic | **9/9 PASS**, exit 0 | 115 ms | 2106 ms |

- Concurrent pair under Swoole coroutine mode: wall 2148 ms / 2154 ms for
  two subscribers on one ~2.1 s task — genuinely concurrent, not
  serialized.
- Coroutine-off concurrent failure mode is the documented G1 condition,
  not a defect: subscriber *a* queued behind *b*'s stream; by the time it
  was served the task was terminal, and it correctly received
  `UNSUPPORTED_OPERATION (-32004)` with full metadata
  (`a2a.remote_error_code`, `a2a.remote_error_reason=UNSUPPORTED_OPERATION`,
  `a2a.http_status=200`).
- Terminal subscribe → UNSUPPORTED_OPERATION; missing subscribe →
  TASK_NOT_FOUND; both metadata-correct on **both** bindings and both
  servers. This confirms the HTTP-200 error-envelope fix in
  `AbstractStreamingA2aClient::consume()` end-to-end (the two checks that
  failed in the first P1 validation run now pass).
- The earlier pacing anomaly (all events timestamped 2145 ms in the first
  P1 run) **does not reproduce**: first events arrive at 109–118 ms in
  every run configuration. Recorded as resolved/transient; the raw-socket
  evidence from G1 and these runs agree on incremental delivery.
- Dead-port check (empirical): streaming client against a port with no
  listener → `TASK_STATE_FAILED`, `a2a.transport_error=connection`,
  clean result, exit 0, no exception escape.
- **Not executed:** disconnect-mid-stream behaviour against the production
  handlers (covered by G1 spike evidence and unit tests only);
  `php -S` concurrent subscribers (single-threaded SAPI limitation,
  documented); Swoole coroutine-off disconnect pinning (G1-documented).

### 5.2 Regression suites (`phpunit --do-not-cache-result`, `--no-coverage`)

| Suite | Result |
|---|---|
| Forge CORE (root) | OK — 202 tests, 16474 assertions (1 pre-existing PHPUnit deprecation) |
| Forge `packages/mezzio` | OK — 162 tests, 672 assertions |
| Forge `packages/storage-sqlite` | OK — 81 tests, 208 assertions |
| Forge `packages/client-http` | OK — 64 tests, 183 assertions |
| Forge `packages/client` | OK — 82 tests, 312 assertions |
| Forge `integration/two-agent` harness | OK — 15 tests, 43 assertions |
| Mona `a2a-module` (from `agent/`) | OK — 231 tests, 2664 assertions (6 pre-existing PHPUnit notices) |
| Mona `A2aRouteRegistrarTest` (targeted) | OK — 7 tests, 66 assertions |

All suites green. Counts match the P1 implementation claims (client suite
82 = 81 + the HTTP-200 envelope test).

## 6. Package-release readiness

**Not ready.** Independent of code correctness:

- Forge is a git submodule-style working tree with **no remotes, no
  upstream, no tags** (`main` at `b08d3d3`, P1 work entirely uncommitted:
  14 modified tracked files + the untracked streaming surface).
- Every sub-package `composer.json` carries local path repositories with
  version overrides (`a2a-forge/client-http`, `client`, `mezzio`,
  `storage-sqlite`), and `agent/composer.json` mirrors them for all five
  Forge packages. These must be removed/replaced before any split or
  Packagist publication; owner decision on split/publishing is still open.
- Package dependency hygiene itself is sound: CORE requires only
  `php >= 8.3` with zero framework references in `src/` (verified by
  grep); `storage-sqlite` pulls only ext-pdo/ext-pdo_sqlite;
  `client-http` requires Guzzle (its only transport implementation — a
  documented design choice); `mezzio` has no ext-swoole requirement.
- README/report documentation gaps (F-13) should close before release.

## 7. Conditions attached to the correctness PASS

1. Swoole deployments serving concurrent subscribers **must** run with
   coroutine mode enabled (G1 condition; reproduced in §5.1).
2. Producers must emit complete artifacts and text-bearing messages, or
   F-01 must be fixed (append carriage + message-frame fidelity).
3. Hosts must front the endpoint with authentication/authorization, or
   accept task-id-as-capability semantics (F-02).
4. Long-history tasks should be sized aware of F-03 hydration cost, or
   the lightweight cursor-path queries implemented.
5. `stream_max_lifetime_seconds` must not be relied on as a hard cap for
   busy streams (F-04).

## 8. Mona streaming-integration readiness

**Not ready — correctly so at this stage.** Mona advertises
`streaming=false` in both card factories; no Mona streaming client wiring,
driver wiring, or card flip exists. The Forge surface Mona would consume
is functionally proven over real sockets on both bindings, but integration
still requires: card opt-in decision, terminal-subscribe UX decision
(currently surfaced as a Failed result with
`UNSUPPORTED_OPERATION` metadata — honest, but a product decision),
continued-task driver availability if Mona wants continued streaming
sends, and the F-02 endpoint-protection decision within Mona's existing
ACL middleware. None of these are P1 defects.

## 9. Git/process state at handoff

- Forge: `main` HEAD `b08d3d3`; 14 tracked files modified (the P1 set),
  P1 untracked files present, nothing staged. Plus this audit report
  (new, untracked). Identical to audit-start baseline.
- Mona root: `main` ahead 7, HEAD `920e7ce2`; unstaged: `m a2a-forge`,
  `M .../A2aRouteRegistrarTest.php` (F-14). Nothing staged.
- Mona agent: `main` ahead 6, HEAD `d01106c`; same single unstaged test
  file. Nothing staged.
- No audit-started processes remain (all validation servers/workers
  stopped by the runner; port 18101 clear; no `swoole-server`,
  `builtin-router`, or `client-stream` processes at handoff).
- Runtime evidence artifacts live only in gitignored
  `integration/p1-validation/run-data/` and `/tmp`.
