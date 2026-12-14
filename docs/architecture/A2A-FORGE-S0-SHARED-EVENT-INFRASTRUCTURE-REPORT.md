# A2A Forge S0 — Shared Event Infrastructure Report (G0 + G3)

- **Date:** 2026-12-14
- **Scope:** implementation of Track P prerequisites G0 (downstream sink exception
  isolation) and G3 (optional event-history cursor contract) in the A2A Forge
  repository only. No streaming, push, HTTP, client, or Mona changes.
- **Git policy honoured:** nothing staged, committed, pushed, tagged, or published;
  all changes left in the Forge working tree for review.

## Evidence labels

**Verified** / **Implemented but not fully verified** / **Inferred** / **Open** /
**Blocked** / **Not implemented** / **Pre-existing** — as defined in Track P §0.

## 1. Initial Git baseline (all three repositories)

**Verified** at S0 start (2026-12-14T07:26Z):

| Repository | HEAD | Branch/upstream | Worktree |
|---|---|---|---|
| Mona root `/Users/angelobono/Projekte/mona` | `eadd3a9452008fe22835f26198407afa35d15f26` | `main`, ahead 2 vs `origin/main` | 1 untracked file: Track P report (preserved untouched) |
| Mona agent `/Users/angelobono/Projekte/mona/agent` | `1b3a1858f83cdc7ca1e4ff604e00ee2bf3732eaf` | `main`, ahead 1 vs `origin/main` | clean |
| A2A Forge `/Users/angelobono/Projekte/mona/a2a-forge` | `9a297269efe33244020e0207ed59b9ede8d6996b` | `main`, **no remotes/upstream** | clean |

- Root gitlink `160000 commit 9a297269… a2a-forge` matches Forge HEAD exactly. **Verified.**
- No concurrent work overlapped S0 scope; no conflict found before modifying files.
- Recent Forge log: `9a29726` logo, `6044499` E6.5 docs, `21aef58` harness, `468d892`
  client package, `000bd4c` client-http docs.

## 2. Exact files changed (Forge working tree only)

Modified (7):

| File | Change |
|---|---|
| `src/ForwardingEventSink.php` | G0: downstream isolation via shared `recordFailure()` helper |
| `src/ListenerFailureHandlerInterface.php` | docblock: hook list gains `'downstream'` |
| `src/ExecutionEvent.php` | `fromPersistedRow()` rehydrator (+106 lines) |
| `src/InMemoryTaskStore.php` | implements `TaskEventCursorReaderInterface` (+79 lines) |
| `packages/storage-sqlite/src/SqliteTaskStore.php` | implements `TaskEventCursorReaderInterface`; docblock correction (+105 lines) |
| `docs/ARCHITECTURE.md` | cursor capability + sink-isolation documentation |
| `packages/storage-sqlite/README.md` | cursor-reader limitation/capability note |

Created (6):

| File | Purpose |
|---|---|
| `src/TaskEventCursorReaderInterface.php` | G3 optional CORE capability contract |
| `src/TaskEventPage.php` | page value object (`events`, `databaseCursor`) |
| `src/TaskSnapshot.php` | snapshot value object (`task`, `databaseCursor`) |
| `tests/ForwardingEventSinkTest.php` | G0 tests (8 tests) |
| `tests/TaskEventCursorReaderTest.php` | G3 CORE/InMemory tests (14 tests) |
| `packages/storage-sqlite/tests/SqliteTaskEventCursorReaderTest.php` | G3 SQLite tests (14 tests) |

Plus this report. No Composer files, schemas, or other packages changed. **Verified**
via `git status --short` / `git diff --stat` (7 modified, 364 insertions, 32 deletions).

## 3. G0 — Downstream sink exception isolation

**Verified implemented and tested.**

`ForwardingEventSink::onEvent()` previously called `$this->downstream?->onEvent($event)`
unguarded after the isolated listener call. It now calls `notifyDownstream()`, which
mirrors `notifyListener()`. Both delegate failure handling to a new private
`recordFailure(string $hook, Throwable $failure)` helper, so the shared semantics exist
exactly once:

1. **Persist first** — `appendEvent` still runs before any notification (unchanged).
2. **Never propagate** — downstream `Throwable` is caught inside `notifyDownstream()`.
3. **Durable diagnostic** — `appendDiagnostic(taskId, 'listener_failure', {hook,
   exception, message})` with `hook='downstream'` (listener uses `'event'`), via the
   existing bypass port (never re-enters the sink/listener). The pre-existing diagnostic
   type name is retained for uniformity; `hook` discriminates the call site.
4. **Failure handler** — invoked exactly once per failure with the same hook string;
   interface docblock updated to list `'downstream'`.
5. **Self-isolation** — failures inside the diagnostic write or the failure handler are
   caught and swallowed (same as listener path before).
6. **Persistence stays loud** — `appendEvent` failures still propagate to the caller;
   downstream is not invoked for an unpersisted event (notification order preserved).
7. **No ordering/sequence change** — sequence assignment, persist→listener→downstream
   order, exactly-one downstream invocation per event, listener behaviour unchanged.

Tests (`tests/ForwardingEventSinkTest.php`, 8 tests / 30 assertions, all passing):
throwing downstream does not propagate and event is persisted first; diagnostic content
(hook/exception/message) recorded; failure handler invoked once with the record and
original exception; throwing diagnostic persistence cannot propagate; throwing failure
handler cannot propagate; non-throwing downstream receives exactly one event with the
assigned sequence and persisted `data.sequence` matches; persistence failure propagates
and downstream is not called; throwing listener + throwing downstream both isolated with
hooks `['event','downstream']`; null-downstream behaviour unchanged.

Regression: `ExecutionLifecycleContractTest` + `ExecutionContractTest` still pass
(31 tests / 94 assertions) — listener semantics untouched by the refactor. **Verified.**

## 4. G3 — Public contract and API rationale

**Verified implemented.** `TaskStoreInterface` is **unchanged** (non-breaking).
New optional CORE capability, following the existing optional-interface pattern
(`StreamingA2aClientInterface`, `TaskListClientInterface`):

```php
interface TaskEventCursorReaderInterface
{
    public function eventsAfter(string $taskId, int $afterDatabaseSequence, int $limit): TaskEventPage;
    public function snapshotWithCursor(string $taskId): TaskSnapshot;
}

final readonly class TaskEventPage   { /** @var list<ExecutionEvent> */ public array $events; public int $databaseCursor; }
final readonly class TaskSnapshot    { public TaskRecord $task; public int $databaseCursor; }
```

Rationale and decisions:

- **Separate interface, not `TaskStoreInterface` methods** — external custom stores keep
  compiling; hosts feature-detect with `instanceof` (same idiom as
  `BoundedHttpClientInterface`).
- **Page object instead of bare event list** — required by diagnostic semantics: a page
  may examine only diagnostic rows, returning zero events but a *moved* cursor. Without
  an explicit cursor field, consumers would stall forever on the same rows.
- **Limit bounds rows examined, diagnostic rows included** — deterministic paging:
  repeatedly calling with the returned cursor always terminates and never re-reads a row.
- **Unknown task** → `A2aError` TASK_NOT_FOUND (`-32001`), identical to `get()`/`history()`.
- **Invalid arguments** (`limit < 1`, cursor `< 0`) → `InvalidArgumentException`, matching
  `GuzzleBoundedHttpClient`'s argument-validation precedent.
- **Empty history** → page `([], afterCursor)`; snapshot cursor `0`. Stable and defined.

## 5. Event rehydration mapping (`ExecutionEvent::fromPersistedRow`)

**Verified.** Persisted row shape (both stores' `appendEvent`, unchanged):
`{type: enum-value|host-type, data: {sequence, metadata, state?, text?, artifact?}}`.

| Persisted field | Rehydrated `ExecutionEvent` field |
|---|---|
| row `type` | `ExecutionEventType::tryFrom()`; unknown/host type → `null` (diagnostic row) |
| `data.sequence` (int, required) | `sequence` (execution sequence, unchanged) |
| `data.metadata` (array) | `metadata` |
| `data.state` (string) | `state` via `A2aTaskState::fromProtocolValue()` |
| `data.text` (string) | `message` = `A2aMessage::text(text, contextId)` — only text was persisted; id/role/non-text parts are **not fabricated** |
| `data.artifact` (array) | `artifact` passthrough |
| task row | `taskId`, `contextId` (context is not stored per-event; taken from the task record) |

Diagnostic handling: rows whose type is `diagnostic`, unknown, or host-specific
(e.g. `listener_failure`, Mona raw types from `appendDiagnostic`) return `null` and are
never events — but their database sequence positions are consumed by the page cursor
(§4), so no stall is possible. **Verified** by dedicated tests in both suites.

Corruption policy (**Verified**, mirrors single-record `get()` strictness vs bulk-listing
leniency in the existing store): an enum-typed row with malformed payload — missing/
non-integer `sequence`, non-array `metadata`/`artifact`, non-string `text`/`state`, or
unparseable state — throws `A2aError::invalidAgentResponse` (`-32006`) naming the task
and type. Corrupt data is never converted into a valid-looking event. No persisted
information was missing for faithful rehydration of supported types; nothing had to be
invented. (**Verified** — append payloads contain every field above.)

## 6. Database cursor vs execution sequence

**Verified and documented in the interface.** The **database sequence** is the per-task,
gap-free, 1-based row position assigned by the store inside the append transaction
(SQLite `a2a_task_events.seq` via `COALESCE(MAX(seq),0)+1`; InMemory: 1-based history
index). All cursor values in G3 are database sequences; `0` = before the first row.
The **execution sequence** (`ExecutionEvent::$sequence`) is the per-execution counter
assigned by `ForwardingEventSink` and persisted inside the payload; rehydrated events
carry it unchanged. The two diverge whenever executions restart/resume or diagnostic
rows interleave — proven by test (execution sequences 10/20/25 → page cursor 3;
non-monotonic execution sequences returned in database order). Existing `history()`
does not expose the database sequence and was left unchanged (public behaviour preserved).

## 7. Snapshot consistency strategy

**Verified.** Invariant: snapshot cursor `S` + `eventsAfter(taskId, S, …)` returns every
later persisted event in order, no gap from the snapshot itself.

- **SQLite:** `snapshotWithCursor()` reads the task record and `COALESCE(MAX(seq),0)`
  inside the existing `transaction()` helper — a deferred read transaction; under WAL
  both reads see one consistent snapshot. **No write lock** (`BEGIN IMMEDIATE` not used;
  only `claimNext` takes it). Concurrent appends either commit before the snapshot
  (visible in both record and cursor) or after (reachable via the cursor) — demonstrated
  by the two-connection test (`concurrentAppenderThroughSecondConnectionIsCoveredBySnapshot`).
- **InMemory:** record and `count(history)` come from the same immutable `TaskRecord`
  value — consistent by construction, deterministic for tests.
- Events are persisted **before** any sink notification (`ForwardingEventSink` order,
  §3), so durable history is never behind a live view — the property that makes the
  cursor strategy race-free without a subscriber registry (none was built, per scope).

## 8. Test commands and exact results

New tests:

| Command | Result |
|---|---|
| `php vendor/bin/phpunit --no-coverage tests/ForwardingEventSinkTest.php` (Forge root) | **OK (8 tests, 30 assertions)** |
| `php vendor/bin/phpunit --no-coverage tests/TaskEventCursorReaderTest.php` (Forge root) | included below; all passing |
| `php vendor/bin/phpunit --no-coverage tests/SqliteTaskEventCursorReaderTest.php` (storage-sqlite) | **OK (14 tests, 44 assertions)** |

Coverage highlights: downstream isolation (7 required scenarios), cursor boundaries,
ascending order, limit/cursor validation, empty history, unknown task, diagnostic
skip+advance incl. diagnostic-only pages and diagnostic-typed events, snapshot coverage,
execution-vs-database sequence distinction, corrupt-row loudness (missing sequence,
unparseable state, raw-inserted corrupt row), restart persistence, second-connection
concurrent append. **Verified.**

Parity: CORE suite asserts the same observable scenarios against `InMemoryTaskStore` as
the SQLite suite against `SqliteTaskStore` (field rehydration, paging, diagnostics,
validation, snapshot) — 14+14 symmetric tests. **Implemented but not fully verified** as a
single shared contract-test trait (suites are mirrored, not literally shared); observable
equivalence is demonstrated by the mirrored assertions.

## 9. Regression results (unchanged packages + Mona, read-only)

Forge (unchanged packages at E6.6 baselines — **Verified**):

| Suite | Command (workdir) | Result | Baseline |
|---|---|---|---|
| CORE | `php vendor/bin/phpunit --no-coverage` (root) | **OK (200 tests, 16412 assertions)** | 178 tests (+22 new) |
| storage-sqlite | `php packages/storage-sqlite/vendor/bin/phpunit -c packages/storage-sqlite/phpunit.xml.dist` | **OK (81 tests, 208 assertions)** | 67 (+14 new) |
| mezzio | same pattern | **OK (141 tests, 540 assertions)** | 141 — unchanged |
| client-http | same pattern | **OK (46 tests, 95 assertions)** | 46 — unchanged |
| client | same pattern | **OK (65 tests, 215 assertions)** | 65 — unchanged |

Mona (read-only, agent repo — **Verified**; no Mona files modified):

| Suite | Result | Baseline |
|---|---|---|
| `modules/a2a-module/tests` | OK (231 tests, 2658 assertions, 6 notices) | identical |
| `ChatOrchestratorA2aDelegationTest` | OK (7 tests, 19 assertions, 7 notices) | identical |
| AutonomousRunner + Persistence | OK (17 tests, 57 assertions) | identical |
| `SwooleWorkerIntegrationTest` | OK (7 tests, 17 assertions) | identical |
| agent-runtime Unit | 262 tests, 826 assertions, **1 failure** | **Pre-existing**: `ConfigProviderTest::invokeReturnsAliasesFactoriesAndRuntimeConfig` — the known stale expectation from E6.6-A, unrelated to S0 (no Mona change; Forge sink change does not touch it) |

## 10. Quality-tool results and blockers

- `php -l` on every changed/created PHP file: **clean** (no syntax errors). **Verified.**
- `composer validate --no-check-publish` (Forge root and `packages/storage-sqlite`):
  **valid**. **Verified.**
- Psalm / PHPCS: **Blocked** — neither binary is installed in any Forge `vendor/bin`
  (only `phpstan`? no: only `php-parse` and `phpunit` are present) and no
  psalm/phpcs composer scripts exist in root or package `composer.json` files.
  Installing them would require modifying Composer files/lockfiles, which this phase
  forbids. Exact obstacle: tooling absent from the locked dependency set. **Not claimed
  as passing.** Code follows existing conventions (strict types, native types, docblocks,
  `#[Override]`, function imports) by inspection.
- No schema change, no new dependency, no new package, no reflection in production code.
  **Verified** via diff.

## 11. Deviations from this prompt

1. **Diagnostic type name for downstream failures:** recorded as the existing
   `'listener_failure'` type with `hook='downstream'` rather than a new type — chosen to
   reuse the existing mechanism exactly as §3.3 of the task requires ("existing diagnostic
   mechanism"). Flagged here for reviewer awareness.
2. **Corruption exception type:** malformed normal rows throw
   `A2aError::invalidAgentResponse` (`-32006`) instead of `InvalidArgumentException` —
   consistent with the store's single-record error surface (`get()` throws `A2aError`).
   Argument validation (limit/cursor) uses `InvalidArgumentException` per transport
   precedent. Both documented in the interface docblock.
3. **Parity tests are mirrored suites, not one shared trait** (§8): factories/paths differ
   per package and existing suites follow per-package conventions; observable equivalence
   is asserted symmetrically.
4. Nothing else deviated: `TaskStoreInterface` untouched, no schema change, no index added
   (the existing `idx_a2a_events_seq` unique index covers `seq > cursor ORDER BY seq LIMIT`),
   blocking client untouched, no Mona files modified, nothing staged/committed.

## 12. Remaining risks and recommended next phase

Risks / open items:

- **Rehydration fidelity limits (documented, not hidden):** message id/role/non-text
  parts were never persisted, so rehydrated `Message` events carry a fresh message id
  and text-only parts (`A2aMessage::text`). Consumers must key on task/sequence, not
  message identity. **Verified** behaviour; acceptable for cursor consumers.
- **`history()` vs cursor reader divergence:** the legacy `history()` accessor still
  returns raw rows without database sequences; future code should prefer the cursor
  contract. No change made (behaviour preservation).
- **Poll-based consumption latency** is a consumer concern (§7 Track P); S0 provides
  reads only — no polling loop exists yet. **Not implemented** (by scope).
- **Psalm/PHPCS unverified** (§10) — install decision belongs to a tooling task.
- **Pre-existing** Mona agent-runtime failure and notices unchanged.

Recommended next phase (per Track P roadmap): the **G1 streaming proof spike** using the
real Mezzio/Swoole stack plus one fallback SAPI, proving lazy-body SSE flush (first frame
before execution completes, disconnect-safe) before P1 server implementation. P2
(push-security baseline) may proceed in parallel; it now has its G0/G3 substrate.

---
*S0 complete: G0 isolation and G3 cursor contract implemented, tested, and regression-
verified. All changes remain unstaged in the A2A Forge working tree.*
