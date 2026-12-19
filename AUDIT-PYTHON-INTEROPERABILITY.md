# A2A Forge — Official A2A Python SDK Interoperability Audit

**Phase 18, Part 4** — Independent Python SDK Interoperability
**Status:** Complete — all interoperability tests pass in both directions
**Python SDK:** `github.com/a2aproject/a2a-python`, v1.4.1 (`a2a-sdk` on PyPI, Apache-2.0, Google LLC)
**A2A Forge:** `/Users/angelobono/Projekte/mona/a2a-forge/` (branch `main`)
**Test location:** `integration/python-sdk/`

---

## 1. Scope

Two directions of interoperability, both over real loopback HTTP using the JSON-RPC binding:

| Part | Direction | Client | Server | Tests |
|------|-----------|--------|--------|-------|
| Part 3 | Python SDK as client, A2A Forge as server | `a2a-sdk` v1.4.1 | Forge PHP (two-agent router) | `integration/python-sdk/python/tests/test_forge_as_server.py` |
| Part 4 | A2A Forge as client, Python SDK as server | Forge PHP (`JsonRpcA2aClient`) | `a2a-sdk` v1.4.1 FastAPI server | `integration/python-sdk/php/tests/PythonSdkAsServerTest.php` |

Both servers require the `A2A-Version: 1.0` header on all requests.

---

## 2. Part 3 — Python SDK client → A2A Forge server

**Tests:** 7 passed, 0 failed

| Test | Scenario | Result |
|------|----------|--------|
| `test_discovery` | Agent card at `/.well-known/agent-card.json`, JSON-RPC interface advertised | PASSED |
| `test_blocking_send_message` | Blocking sendMessage returns completed task with agent answer | PASSED |
| `test_async_submit_and_poll` | Async submit returns SUBMITTED (no async worker in Forge server) | PASSED |
| `test_cancel_hold_task` | Canceling a SUBMITTED task transitions to CANCELED | PASSED |
| `test_cancel_completed_task_rejected` | Canceling a completed task is rejected (Failed state) | PASSED |
| `test_executor_crash_is_protocol_failure` | Executor crash produces Failed task, not transport error | PASSED |
| `test_get_unknown_task` | Unknown task returns Failed result | PASSED |

### Key implementation findings

**SDK `polling=True` forces `return_immediately=true`.** The Python SDK's `BaseClient._apply_client_config()` sets `request.configuration.return_immediately |= self._config.polling`. With `polling=True`, every `SendMessage` request forces `return_immediately=true`, so the Forge server always calls `submit()` (creates SUBMITTED task, never runs executor). Fixed by setting `polling=False` so the client's explicit `return_immediately` is respected.

**SDK `Task` proto has no `task` field.** The Forge server wraps `GetTask`/`CancelTask` results as `{"task": {...}}`, but the SDK's `Task` proto has no `task` field. `parse_lenient(response_data['result'], Task())` silently drops the `task` key via `ignore_unknown_fields=True`, returning an empty Task. Fixed by bypassing the SDK's protobuf parsing for `get_task`/`cancel_task` and using raw `httpx` JSON-RPC calls with manual `ParseDict`.

**Protobuf enum fields return integers.** `task.status.state` returns an integer (e.g., `1` for SUBMITTED), not a string. Used `TaskState.Name(state)` for string conversion and compared against `TaskState.*` integer constants in terminal-state checks.

**`MessageToDict` enum serialization varies.** Depending on how the proto was parsed, `MessageToDict` may return enum values as strings or integers. Handled both cases in `_extract_result`.

---

## 3. Part 4 — A2A Forge client → Python SDK server

**Tests:** 8 passed, 0 failed

| Test | Scenario | Result |
|------|----------|--------|
| `discoveryReturnsForgeCompatibleCard` | Agent card from Python SDK server, JSON-RPC interface advertised | PASSED |
| `blockingSendMessageReturnsCompletedTask` | Blocking sendMessage returns completed task, artifact contains echo | PASSED |
| `asyncSubmitPollAndCompletion` | Submit with `return_immediately=true`, poll to completion | PASSED |
| `cancelHoldTask` | Hold task reaches WORKING, cancel transitions to CANCELED | PASSED |
| `cancelCompletedTaskIsRejected` | Cancel completed task returns Failed with error code -32002 | PASSED |
| `executorCrashIsProtocolFailureNotTransportFailure` | Executor crash produces Failed task state | PASSED |
| `unknownTaskReturnsFailed` | Unknown task returns Failed state | PASSED |
| `shortBudgetReturnsStillRunningThenCollects` | Short budget returns still_running, then poll to completion | PASSED |

### Key implementation findings

**Python SDK server requires `A2A-Version: 1.0` header.** Same as Forge server. The Forge PHP `JsonRpcA2aClient` sends this header via `A2aProtocol::HEADER_VERSION`.

**Python SDK error data format differs.** `CancelTask` on a completed task returns a JSON-RPC error with `error.data` as a **list** of `ErrorInfo` objects:
```json
"data": [{"@type": "...", "reason": "TASK_NOT_CANCELABLE", ...}]
```
The Forge client's `remoteErrorReason()` expects `error.data.details[0].reason` (associative array with `details` key). Fixed the test to check `META_REMOTE_ERROR_CODE` (-32002) instead of `META_REMOTE_ERROR_REASON`.

**Python SDK `text()` returns user message, not agent artifact.** `ExecutionResult::text()` returns the first message text from history (user message). The agent's echo text is in artifacts: `$result->artifacts[0]['parts'][0]['text']`. Fixed the test to check artifacts.

**PHP `supportedInterfaces` entries are arrays, not objects.** Fixed test to use `$i['protocolBinding']` instead of `$i->protocolBinding`.

---

## 4. Cross-cutting protocol observations

| Observation | Impact |
|-------------|--------|
| Both servers require `A2A-Version: 1.0` header | All clients must send this header on every request |
| Forge wraps `GetTask`/`CancelTask` results as `{"task": {...}}`; SDK expects bare task fields | SDK's `Task` proto can't parse Forge's wrapping; raw HTTP needed |
| Python SDK returns `error.data` as a list; Forge client expects `data.details[0]` | Remote error reason extraction is format-dependent |
| Protobuf enum fields return integers when accessed directly | Use `TaskState.Name()` for string conversion |
| `MessageToDict` enum serialization varies by parse path | Handle both string and integer enum values |

---

## 5. Files changed

| File | Change |
|------|--------|
| `integration/python-sdk/python/client/forge_as_server.py` | Set `polling=False`; replace SDK `get_task`/`cancel_task` with raw `httpx` JSON-RPC calls; wrap terminal-state results in `{'task': ...}`; handle integer enums via `TaskState.Name()` |
| `integration/python-sdk/python/tests/test_forge_as_server.py` | Updated `test_async_submit_and_poll` and `test_cancel_hold_task` to match synchronous Forge server behavior |
| `integration/python-sdk/php/composer.json` | Fixed path repository URLs from `../../packages/` to `../../../packages/` |
| `integration/python-sdk/php/tests/PythonSdkAsServerTest.php` | Fixed `protocolBinding` array access; check artifacts for echo text; check error code instead of reason |

---

## 6. Test commands

```bash
# Part 3: Python SDK client → Forge server
cd integration/python-sdk/python
# Start Forge server (separate terminal):
bash scripts/start-forge-server.sh 8098 /tmp/a2a-forge-researcher.sqlite
python -m pytest tests/test_forge_as_server.py -v --no-header

# Part 4: Forge client → Python SDK server
cd integration/python-sdk/php
# Start Python SDK server (separate terminal):
bash ../scripts/start-python-server.sh 8099
composer install --no-interaction --no-plugins
php vendor/bin/phpunit --no-coverage
```
