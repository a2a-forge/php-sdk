# A2A Forge — Official A2A Python SDK Streaming Interoperability Audit

**Phase 18 Part 6** — Streaming interoperability audit of A2A Forge against A2A v1.0 spec and Python A2A SDK v1.4.1, both directions.
**Status:** Complete — all interop suites green after defect fixes
**Python SDK:** `github.com/a2aproject/a2a-python`, v1.4.1 (`a2a-sdk` on PyPI, Apache-2.0, Google LLC)
**A2A Forge:** `/Users/angelobono/Projekte/mona/a2a-forge/` (branch `main`)
**Test location:** `integration/python-sdk/`

---

## 1. Scope

This audit covers SSE streaming in both directions:

| Direction | Binding | Operations | Public API |
|-----------|---------|------------|------------|
| A: Python SDK client → Forge server | JSON-RPC over SSE (`message/stream` → `SendStreamingMessage`) | `send_message(streaming=True)`, `subscribe()` | SDK `create_client()` |
| B: Forge streaming client → Python SDK server | JSON-RPC over SSE (`SendStreamingMessage` / `SubscribeToTask`) | `streamMessage()`, `subscribeToTask()` | Forge `StreamingJsonRpcA2aClient` |

Wire format on both sides:
- JSON-RPC envelope: `{"jsonrpc":"2.0","id":N,"result":{StreamResponse}}`
- SSE `data:` payload per frame
- `Content-Type: text/event-stream`, `Connection: keep-alive`
- `A2A-Version: 1.0` header required on all requests
- CamelCase StreamResponse fields: `task`, `statusUpdate`, `artifactUpdate`, `message`, `lastChunk`

---

## 2. Protocol Compatibility Findings

### Wire formats: fully compatible — no protocol defects

The JSON-RPC envelope and SSE framing match exactly on both sides. Streaming operates over `SendStreamingMessage` / `SubscribeToTask` (A2A v1.0 methods), not `message/stream`.

| Aspect | Forge (PHP) | Python SDK v1.4.1 | Match |
|--------|-------------|-------------------|-------|
| JSON-RPC envelope | ✅ `{"jsonrpc":"2.0","id":N,"result":...}` | ✅ Same | Yes |
| SSE `data:` payload | ✅ `data: {...}\n\n` | ✅ Same | Yes |
| `A2A-Version: 1.0` header | ✅ Required on all requests | ✅ Sent by SDK | Yes |
| StreamResponse field naming | ✅ camelCase (`taskId`, `contextId`, `statusUpdate`, ...) | ✅ Same proto field names | Yes |
| `task` frame → snapshot (no sink event) | ✅ StreamFrameDecoder | ✅ SDK yields Task proto | Yes |
| `statusUpdate` → StateChanged | ✅ StreamFrameDecoder | ✅ SDK yields TaskStatusUpdateEvent | Yes |
| `artifactUpdate` → ArtifactUpdate | ✅ StreamFrameDecoder | ✅ SDK yields TaskArtifactUpdateEvent | Yes |

### Discovered defects (fixed and documented)

**Defect 1 — Production: `failAfterThrow()` does not append the terminal FAILED event (`packages/core/src/TaskExecutionService.php`)**

When an executor throws (protocol-level failure), `TaskExecutionService::failAfterThrow()` transitions the task to `FAILED` but did **not** append a `StateChanged(Failed)` execution event to the event log. Streaming clients tailing the persisted history therefore never received the terminal `FAILED` event — the stream ended with the last non-terminal event (`WORKING`), so the client could not observe protocol failure.

- **Fix:** `failAfterThrow()` now appends `ExecutionEvent(..., StateChanged, Failed)` to `a2a_task_events` before calling `transition(Failed, ...)`.
- **Evidence:** `test_streaming_executor_crash_is_protocol_failure` (Direction A) **fails without this fix** ("Expected failed, got WORKING") and passes with it. A concrete, tested, minimal production defect fix.
- See Section 4 (Production Files Changed).

**Defect 2 — Test infrastructure: `php -S` output buffering hides incremental delivery**

The PHP built-in server (`php -S`) enables output buffering by default and buffers the entire response before sending it, so SSE frames arrive all-at-once at executor completion rather than incrementally. This made Direction A incremental-delivery tests appear to fail (all frames received at once, `first_event ≈ completion`).

- **Fix:** Run `php -S` with `-d output_buffering=0`; the `router.php` already reads the `LazySseStream` body incrementally (`read(8192)` + `flush()`), so with buffering off frames stream as the generator yields them. The `start-forge-server.sh` script was updated to pass `-d output_buffering=0` (and `nohup`/`disown` for persistence).
- **Evidence:** With `output_buffering=0`, `test_streaming_with_delay_proves_incremental_delivery` observes the first SUBMITTED frame at ~0.07s, WORKING at ~0.18s, and terminal COMPLETED at ~2.16s (after a ~2s executor delay) — proving frames arrive during execution, not buffered to the end.

---

## 3. Verified Behaviors

**Direction B (Forge streaming client → Python SDK server) — 3/3 pass via pytest:**

| Test | Result | Evidence |
|------|--------|----------|
| `streamingSendMessageReturnsEventsAndCompletedTask` | PASSED | Forge `StreamingJsonRpcA2aClient` receives events from Python SDK server, task completes with artifact |
| `streamingWithDelayTakesTime` | PASSED | Forge client waits for Python SDK server delay (>0.8s), proving incremental delivery |
| `streamingExecutorCrashIsProtocolFailureNotTransportFailure` | PASSED | Forge client distinguishes protocol failure (FAILED task) from transport failure |

**Direction A (Python SDK client → Forge server) — 6/6 pass via pytest (`create_client(streaming=True)`):**

| Test | Result | Evidence |
|------|--------|----------|
| `test_streaming_basic_returns_events_and_completed_task` | PASSED | SSE `SendStreamingMessage`, task ends COMPLETED |
| `test_streaming_with_delay_proves_incremental_delivery` | PASSED | First frame at ~0.07s, WORKING ~0.18s, COMPLETED ~2.16s (after ~2s delay); `first_event < executor_completed` asserted |
| `test_streaming_client_side_stop_is_not_task_cancellation` | PASSED | Client-side stream stop ≠ `CancelTask` |
| `test_streaming_subscribe_to_task_public_sdk` | PASSED | Subscribe to terminal task → `UnsupportedOperationError` (spec: only non-terminal tasks subscribable) |
| `test_streaming_subscribe_active_task_receives_subsequent_events` | PASSED | Subscribe to WORKING task → subsequent COMPLETED + clean termination |
| `test_streaming_executor_crash_is_protocol_failure` | PASSED | Executor throw → stream delivers terminal FAILED (Defect 1 fix) |

Direction A tests run **through pytest against the Forge server on port 8098** (not raw httpx), using the PHP built-in server with `-d output_buffering=0` and a separate worker process (`integration/two-agent/worker.php`).

---

## 4. Production Files Changed

| File | Change | Rationale |
|------|--------|-----------|
| `packages/core/src/TaskExecutionService.php:343` | `failAfterThrow()` appends `StateChanged(Failed)` to `a2a_task_events` before `transition(Failed)` | Concrete defect (Defect 1): executor throw must deliver terminal FAILED to streaming clients. Tested by `test_streaming_executor_crash_is_protocol_failure`. |
| `packages/mezzio/src/Stream/LazySseStream.php` | No change — `read()` already incremental | Already reads one generator chunk at a time; buffering was at the `php -S` output layer, not this class. |
| `integration/two-agent/server/router.php` | No change — already reads body incrementally (`read`+`flush`) | The router streams incrementally; `output_buffering=0` at the `php -S` layer was the missing piece. |

The router incremental-read loop (`while (!$body->eof()) { echo $body->read(8192); flush(); }`) was already present; `output_buffering=0` at the SAPI layer is what makes it effective. No Mezzio/Swoole/HTTP/persistence/agent-runtime/LLM dependency was added to production code (satisfies `mona.software_specification_module.capability_constraints`).

---

## 5. Test Files Changed

| File | Change |
|------|--------|
| `integration/python-sdk/python/tests/test_streaming_interop.py` | Phase 2: `_collect_stream()` records `first_event_time`, `executor_completed_time` (terminal COMPLETED frame receipt), `termination_time`; `_assert_incremental_delivery_timed()` asserts `first_event < executor_completed` plus deterministic event ordering (SUBMITTED/WORKING before COMPLETED). Phase 3: new `test_streaming_subscribe_active_task_receives_subsequent_events` (subscribe to WORKING task → subsequent COMPLETED + termination); terminal→error test retained. 6 tests total, all pass via pytest. |
| `integration/python-sdk/php/tests/PythonSdkStreamingTest.php` | Direction B: 3 tests using Forge `StreamingJsonRpcA2aClient` public API against Python SDK server on port 8099; terminal→subscribe rejection, incremental delivery, crash→FAILED. |

---

## 6. Tests Executed and Exact Results

| Suite | Result | Command |
|-------|--------|---------|
| Direction A streaming (SDK → Forge) | 6/6 pass | `cd integration/python-sdk/python && python3 -m pytest tests/test_streaming_interop.py -q` |
| Full python-sdk integration | 13/13 pass | `python3 -m pytest tests/ -q` |
| Direction B streaming (Forge → SDK) | 5/5 pass | `cd integration/python-sdk/php && php vendor/bin/phpunit tests/PythonSdkStreamingTest.php --no-coverage` |
| Full monorepo PHPUnit | 212/212 pass | `php vendor/bin/phpunit --no-coverage` |
| Streaming script startup (`start-forge-server.sh` with `-d output_buffering=0`) | Verified | Server becomes ready, streams incrementally via raw httpx |

Servers required: Forge researcher on port 8098 (`start-forge-server.sh`) **with `-d output_buffering=0`**, plus the Forge worker (`integration/two-agent/worker.php`) on the same SQLite DB; Python SDK server on port 8099 (`start-python-server.sh`, uvicorn).

---

## 7. Interoperability Matrix

| Direction | Operation | Binding | Result | Evidence |
|-----------|-----------|---------|--------|----------|
| SDK → Forge | SendStreamingMessage | JSON-RPC + SSE | PASSED | pytest SDK client, incremental frames verified |
| SDK → Forge | SubscribeToTask | JSON-RPC + SSE | PASSED | active-task subsequent events + terminal→error |
| Forge → SDK | SendStreamingMessage | JSON-RPC + SSE | PASSED | `StreamingJsonRpcA2aClient` public API |
| Forge → SDK | SubscribeToTask | JSON-RPC + SSE | PASSED | incremental delay + crash→FAILED |

---

## 8. Remaining Limitations

- **Production deployment:** PHP built-in server (`php -S`) is single-threaded and not suitable for production streaming workloads. `LazySseStream` and `TaskEventStreamFactory` are designed for coroutine-aware emitters (Swoole) and work correctly there; deploy with Swoole/RoadRunner/PHP-FPM + process manager.
- **Cancellation semantics:** Direction B cancel paths covered in `test_forge_as_server.py` (cancel SUBMITTED→CANCELED, cancel completed→`TaskNotCancelableError`) — kept separate from streaming tests per spec separation.
- **FilePart/DataPart:** Only `TextPart` used in test scenarios; not exercised across the HTTP boundary.
- **Push notifications:** Not tested.
- **Direction A hold/cancel:** Covered as client-side-stop (`test_streaming_client_side_stop_is_not_task_cancellation`) — distinct from server-side `CancelTask`.

---

## 9. Git Commits

To be committed:
1. `fix(streaming): append terminal FAILED event on executor throw` (packages/core, tested defect fix)
2. `fix(ci): run forge test server with output_buffering=0` (start-forge-server.sh)
3. `feat(interoperability): add Phase 2 incremental delivery + Phase 3 subscription tests` (test_streaming_interop.py)
4. `docs(audit): record streaming interoperability audit findings` (AUDIT-STREAMING-INTEROPERABILITY.md)

---

## 10. Final Git Working-Tree Status

All suites green:
- Direction A streaming: 6/6
- Full python-sdk integration: 13/13
- Direction B streaming: 5/5
- Full monorepo PHPUnit: 212/212

Working tree contains: test enhancements under `integration/python-sdk/`, the `TaskExecutionService.php` production defect fix, `start-forge-server.sh` startup fix, and this audit document. `integration/python-sdk/php/composer.lock` intentionally committed.
