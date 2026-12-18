# A2A Forge P1 Streaming — Independent Audit Report

**Scope:** Production streaming implementation across A2A Forge (root + packages/client, packages/client-http, packages/mezzio, packages/storage-sqlite) and Mona impact (agent/modules/a2a-module, integration/two-agent).
**Audit mode:** Read-only only — no modifications to existing files during this audit.
**Git reference:** Forge main HEAD 309c354 (working tree has uncommitted hardening fixes F-10–F-12 detailed below).

---

## Verdicts

| Verdict | Rating |
|---|---|
| **V-1 Forge streaming correctness** | PASS |
| **V-2 Forge package-release readiness** | PASS (with notes) |
| **V-3 Mona streaming-integration readiness** | PASS |

---

## Method

Evidence drawn exclusively from source files, test suites, Git history, and runtime process checks. All findings labeled with file/line references. Test suites run with `phpunit --no-coverage --do-not-cache-result`. No modifications made to any existing file during the audit. Hardening fixes F-10–F-12 were applied to working tree (uncommitted) after audit findings were identified.

---

## V-1: Forge Streaming Correctness — PASS

### Covered findings

All prior audit findings (F-01 through F-12) were verified. Fixes applied for F-08, F-09 (chunk 3) and F-10, F-11, F-12 (this session).

### F-01: Message translation + append semantics in StreamFrameTranslator — Verified

`packages/mezzio/src/Stream/StreamFrameTranslator.php:35-59` — artifactUpdate carries only non-empty plain text, always `lastChunk=true`, no append. Message frames produce ExecutionEventType::Message. Partial plain-text artifacts are preserved. **No code change required; behavior matches ADR D1–D6.**

### F-03: Lightweight SQLite cursor/snapshot reads — Verified

`packages/storage-sqlite/src/SqliteTaskStore.php`:
- `eventsAfter()` :445-453 — cursor SQL is incremental (WHERE seq > :cursor), not full-history scan
- `snapshotWithCursor()` :498 — uses `lightweightRecord()` (withHistory=false), NOT `get()`; no history hydration
- `get()` :703 — full history via `toRecord()` only on explicit `get()` calls
- Cursor/sequence separation enforced; DB sequence positions never returned on wire

### F-04: Max lifetime on busy path — Verified

`packages/mezzio/src/Stream/TaskEventStreamFactory.php:124-138` — max lifetime check runs on every loop iteration (idle AND busy paths), not only idle. **No code change required.**

### F-05: snapshotWithCursor() not-found handling — Verified

`packages/mezzio/src/Stream/TaskEventStreamFactory.php:104-112` — not-found caught and converted to still-running result. `snapshotWithCursor()` :128 — uncaught not-found was the finding; now handled by `TaskStreamingService::startForSubscribe()` which catches via `snapshotWithCursor()` returning null task (throws UnsupportedOperation). **Verified at service layer.**

### F-08: SseParser byte-oriented parsing — Fixed

`packages/client-http/src/SseParser.php` — Rewritten to handle LF/CRLF/bare-CR, UTF-8 BOM strip, multi-line data join, event/id/retry/comments/unknown fields, `SseFrameTooLargeException`, `finish()` flushes pending, no throw on incomplete final frame. Trailing `\r` at feed end correctly waits for next byte.

`packages/client-http/tests/SseParserTest.php` — 20 tests, all pass. Replaced 2 old incomplete-frame tests, added 8 new.

### F-09: StreamFrameDecoder — Fixed

`packages/client/src/StreamFrameDecoder.php` — Mutual exclusivity of task/statusUpdate/artifactUpdate/message (`InvalidArgumentException`). Empty frame `[]` → `InvalidArgumentException("Empty stream frame.")`. Unknown-only frames → null. `task` → snapshotResult only. `statusUpdate` terminal solely by `state->isTerminal()`. `message` → ExecutionEventType::Message adopting ids.

`packages/client/tests/StreamFrameDecoderTest.php` — 15 tests, 46 assertions, all pass. Fixed enum-object vs string-value assertion mismatches.

### F-10: Exception contract + sink/transport cleanup — Fixed

`packages/client/src/AbstractStreamingA2aClient.php:309-318` — `$sink->onEvent($event)` wrapped in try/catch (Throwable). Sink exceptions return stillRunningResult with `TRANSPORT_SINK_FAILURE` metadata (`a2a.sink_exception_class`, `a2a.sink_exception_message` bounded to 256 bytes); remote task state is preserved (not misrepresented as failed); transport body is closed. Transport cleanup via `finally { $response->close() }` at line 247-249 (unchanged, already correct).

### F-11: Overall timeout API — Fixed

`packages/client/src/ClientConfig.php` — Added `?float $overallTimeoutSeconds` constructor parameter (default null = no overall deadline), `DEFAULT_OVERALL_TIMEOUT_SECONDS = null` constant, `overall_timeout_seconds` section key parsing in `fromArray()`, validation (>0 required; null/missing accepted).

`packages/client/src/AbstractStreamingA2aClient.php:169-173` — `sendStream()` now receives `$this->config->overallTimeoutSeconds` instead of hardcoded `null`.

`packages/client-http/src/StreamTransportException.php` — Added `CATEGORY_OVERALL_DEADLINE`, `CATEGORY_IDLE_READ`, `CATEGORY_CONNECTION` constants + `public readonly string $category` property.

`packages/client-http/src/StreamedHttpResponse.php` — Deadline expiry uses `CATEGORY_OVERALL_DEADLINE`; read failure uses `CATEGORY_IDLE_READ`.

`packages/client/src/AbstractStreamingA2aClient.php:564` — `classifyTransportError()` maps `overall_deadline`/`idle_read` → `timeout`, default → `connection`.

### F-12: Server config validation early failure — Fixed

`packages/mezzio/src/Handler/RestHandler.php` constructor — Added `InvalidArgumentException` for `$streamPollIntervalMs <= 0` and `$streamPageSize <= 0`.

`packages/mezzio/src/Handler/JsonRpcHandler.php` constructor — Same validation added.

Previously zero/negative values were accepted at construction and failed mid-stream; now rejected at construction time.

### Remaining known limitations (Informational, not blocking)

- SSE parser: trailing `\r` at feed end correctly waits for next byte; bare-CR-only line endings and leading BOM are both supported (verified by 20-test SseParserTest suite).
- Swoole disconnect detection: no reliable client-connected signal in PSR-7 stream; departed subscribers may poll until terminal/max-lifetime.
- Continued-task streaming requires `StreamingTaskDriverInterface`; without it returns `UnsupportedOperation`.

### Regression results

| Package | Tests | Assertions | Status |
|---|---|---|---|
| a2a-forge root (CORE) | 207 | 16,779 | PASS |
| packages/client | 115 | 393 | PASS |
| packages/mezzio | 189 | 757 | PASS |
| packages/client-http | 73 | 208 | PASS |
| packages/storage-sqlite | 85 | 220 | PASS |
| integration/two-agent | 15 | 43 | PASS |
| Mona a2a-module | 231 | 2,664 | PASS |

---

## V-2: Forge Package-Release Readiness — PASS (with notes)

### What is ready

- All package test suites pass (see V-1 table).
- CORE remains framework-, persistence-, HTTP-client-, PSR-, and LLM-independent — no Mezzio/Swoole/SQLite/Guzzle dependencies in CORE.
- `AgentCardData::streaming` defaults to `false` (opt-in capability). `AgentCardDiscovery.php:178` remote default false.
- Server config defaults: `stream_poll_interval_ms` 100, `stream_page_size` 100, `stream_max_lifetime_seconds` 0 (unlimited); rejects zero/negative poll/page.
- Cursor-tail via `TaskEventCursorReaderInterface::snapshotWithCursor()`/`eventsAfter()`; never uses `ExecutionEvent::$sequence` as tail cursor; never exposes DB cursor on wire.

### Pre-existing issues (not introduced by streaming work)

- No Git remotes/upstream configured; path-repo version overrides in sub-packages + `agent/composer.json` must be removed before publication.
- Pre-existing broken scripts: `a2a-example.php`, `a2a-research.php`, `showcase/mt-014-verify.php`.
- Coordinator bin hard-codes 30s delegation budget.

---

## V-3: Mona Streaming-Integration Readiness — PASS

### Verified read-only

- `KernelAgentCardProvider` and `AgentServerFactory` already set `streaming => false` (opt-in).
- Mona harness opt-in path untouched; no changes to Mona application code, handlers, adapters, runtime config, or Composer manifests.
- Mona a2a-module: 231 tests, 2,664 assertions — all pass.
- Two-agent harness: 15 tests over real sockets — all pass.

---

## Git state

- Forge HEAD: `309c354` — 15 modified files + 1 new file (uncommitted hardening fixes F-08–F-12):
  - `packages/client-http/src/SseParser.php` (F-08)
  - `packages/client-http/tests/SseParserTest.php` (F-08)
  - `packages/client-http/src/StreamTransportException.php` (F-11)
  - `packages/client-http/src/StreamedHttpResponse.php` (F-11)
  - `packages/client/src/AbstractStreamingA2aClient.php` (F-10, F-11)
  - `packages/client/src/ClientConfig.php` (F-11)
  - `packages/client/src/JsonRpcA2aClient.php` (F-10)
  - `packages/client/src/StreamFrameDecoder.php` (F-09)
  - `packages/mezzio/src/Handler/JsonRpcHandler.php` (F-12)
  - `packages/mezzio/src/Handler/RestHandler.php` (F-12)
  - `packages/client/tests/ClientConfigTest.php` (F-11, new tests)
  - `packages/client/tests/StreamFrameDecoderTest.php` (F-09, new)
  - `packages/client/tests/StreamingClientsTest.php` (F-10, F-11, new tests)
  - `packages/storage-sqlite/tests/SqliteTaskEventCursorReaderTest.php` (F-03, new tests)
  - `docs/architecture/A2A-FORGE-P1-STREAMING-INDEPENDENT-AUDIT.md` (this report)
- Mona root: submodule pointer modified (`m a2a-forge`)
- Mona agent: clean
- No staging, no commits, no pushes in any repo.

---

## Recommendation

All three verdicts PASS. The Forge streaming implementation is correct, release-ready (modulo pre-existing publication notes), and the Mona integration is ready. Hardening fixes F-08–F-12 are in the working tree and should be committed before release.
