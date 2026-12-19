# A2A Forge — Official A2A Python SDK Interoperability Audit & Remediation

**Phase 18 Part 5.2** — Test integrity strengthening
**Status:** Complete — both interop directions pass through genuine SDK APIs
**Python SDK:** `github.com/a2aproject/a2a-python`, v1.4.1 (`a2a-sdk` on PyPI, Apache-2.0, Google LLC)
**A2A Forge:** `/Users/angelobono/Projekte/mona/a2a-forge/` (branch `main`, commit `a133a47`)
**Test location:** `integration/python-sdk/`

---

## 1. Confirmed Root Causes

Three confirmed protocol compatibility defects were identified and fixed:

### Defect 1: Forge wraps GetTask/CancelTask results incorrectly

**Root cause:** The A2A Forge server (PHP Mezzio handler) serialized `GetTask` and `CancelTask` JSON-RPC results as `{"task": {...}}`, wrapping the `Task` object inside a `task` key.

**Protocol requirement (A2A v1.0):** `GetTask` and `CancelTask` return a bare `Task` object as the JSON-RPC `result`, not wrapped in a `task` property. Only `SendMessage` returns a `SendMessageResponse` which has a `task` field.

**Python SDK impact:** The SDK calls `parse_lenient(response_data['result'], Task())`. Because `Task` proto has no `task` field, the unknown key is silently dropped via `ignore_unknown_fields=True`, returning an empty `Task` with no status, artifacts, or id.

**Fix:** `packages/mezzio/src/Handler/JsonRpcHandler.php` — changed `GetTask` and `CancelTask` handlers to return `$this->result($this->objects->taskFromRecord($record), $id)` instead of `['task' => ...]`.

### Defect 2: Forge client cannot parse Python SDK error.data format

**Root cause:** `JsonRpcA2aClient::remoteErrorReason()` only handled Forge's server format where `error.data` is a `google.rpc.Status` object with a `details` array containing `ErrorInfo` objects:

```php
error.data = { 'details': [ { '@type': ..., 'reason': 'TASK_NOT_FOUND', ... } ] }
```

The Python SDK serializes `error.data` as a direct list of `ErrorInfo` objects:

```php
error.data = [ { '@type': ..., 'reason': 'TASK_NOT_CANCELABLE', ... } ]
```

**Protocol requirement (A2A v1.0):** `error.data` may contain structured detail objects. Clients must handle the format gracefully regardless of whether details are wrapped or a direct list.

**Fix:** `packages/client/src/JsonRpcA2aClient.php` — rewrote `remoteErrorReason()` to handle both formats:
- Format A (Forge): `error.data.details[0].reason`
- Format B (Python SDK): `error.data[0].reason`

### Defect 3: Python tests used raw HTTP instead of SDK calls

**Root cause:** Part 3 tests bypassed the Python SDK's `get_task()` and `cancel_task()` methods with raw `httpx` requests because Defect 1 made the SDK methods return empty `Task` objects.

**Fix:** After fixing Defect 1, replaced raw `httpx` JSON-RPC calls in `forge_as_server.py` with genuine SDK calls: `client.get_task(ParseDict(...))` and `client.cancel_task(ParseDict(...))`.

### Defect 4: Python test client hides SDK exception semantics

**Root cause:** `forge_as_server.py` caught the broad `A2AError` base class in `get_task()` and `cancel_task()`, converting protocol failures into synthetic failed-task dictionaries. This hid the actual SDK exception types (`TaskNotFoundError`, `TaskNotCancelableError`) from tests. Additionally, `TaskNotFoundError` was referenced in `send_message()` without being imported.

**Fix:** Removed the broad `except A2AError` from `get_task()` and `cancel_task()`, letting SDK exceptions propagate. Imported `TaskNotFoundError` (used by `send_message()` polling loop). Tests now assert the actual SDK exception types via `pytest.raises()`.

---

## 2. Production Files Changed

| File | Change |
|------|--------|
| `packages/mezzio/src/Handler/JsonRpcHandler.php` | `GetTask` and `CancelTask` return bare task fields instead of `{'task': ...}` wrapper |
| `packages/client/src/JsonRpcA2aClient.php` | `remoteErrorReason()` handles both Forge `details[]` wrapper and Python SDK list format |
| `integration/python-sdk/python/client/forge_as_server.py` | Replaced raw `httpx` calls with genuine SDK `get_task()`/`cancel_task()`; removed broad `except A2AError` that converted exceptions into synthetic results; `TaskNotFoundError` imported for polling loop |

---

## 3. Test Files Changed

| File | Change |
|------|--------|
| `packages/mezzio/tests/Handler/JsonRpcHandlerTest.php` | Updated `GetTask`/`CancelTask` assertions from `$body['result']['task']['...']` to `$body['result']['...']` (bare task format) |
| `packages/client/tests/JsonRpcA2aClientTest.php` | Added 5 regression tests: Python SDK error.data list format, unknown detail type, empty detail array, multiple detail entries, Forge `details[]` format still works |
| `integration/python-sdk/php/tests/PythonSdkAsServerTest.php` | `cancelCompletedTaskIsRejected` asserts `META_REMOTE_ERROR_REASON` === `'TASK_NOT_CANCELABLE'`; `unknownTaskReturnsFailed` now also asserts `META_REMOTE_ERROR_CODE` === `-32001` and `META_REMOTE_ERROR_REASON` === `'TASK_NOT_FOUND'` |
| `integration/python-sdk/python/tests/test_forge_as_server.py` | `test_discovery` uses public `A2ACardResolver.get_agent_card()` (no private `_card` access); `test_get_unknown_task` asserts `pytest.raises(TaskNotFoundError)`; `test_cancel_completed_task_rejected` asserts `pytest.raises(TaskNotCancelableError)` |
| `integration/python-sdk/python/client/forge_as_server.py` | Removed broad `except A2AError` from `get_task()`/`cancel_task()`; exceptions propagate to callers |
| `integration/python-sdk/python/tests/conftest.py` | Disables `OTEL_INSTRUMENTATION_A2A_SDK_ENABLED` for test environment |
| `integration/python-sdk/python/pytest.ini` | New: `asyncio_default_fixture_loop_scope = function` |
| `integration/python-sdk/php/phpunit.xml.dist` | Removed obsolete `convertDeprecationsToExceptions` and `<errorConversion>` (PHPUnit 13) |
| `integration/python-sdk/python/client/forge_as_server.py` | Fixed invalid escape sequence `\\C` in docstring |
| `integration/python-sdk/README.md` | Updated test scenario descriptions to reflect exception-based error verification |
| `integration/python-sdk/python/tests/conftest.py` | Fixed invalid escape sequence `\\C` in docstring |

---

## 4. Python SDK Version

- **Repository:** https://github.com/a2aproject/a2a-python
- **Version:** 1.4.1 (pinned in `integration/python-sdk/python/requirements.txt`)
- **Package:** `a2a-sdk==1.4.1`

---

## 5. Tests Executed and Exact Results

### PHP unit tests

| Package | Tests | Assertions | Result |
|---------|-------|------------|--------|
| `packages/client` | 120 | 418 | OK |
| `packages/mezzio` | 189 | 758 | OK |

### Interop Direction A: Python SDK client → Forge server

| Test | Result |
|------|--------|
| `test_discovery` | PASSED |
| `test_blocking_send_message` | PASSED |
| `test_async_submit_and_poll` | PASSED |
| `test_cancel_hold_task` | PASSED |
| `test_cancel_completed_task_rejected` | PASSED |
| `test_executor_crash_is_protocol_failure` | PASSED |
| `test_get_unknown_task` | PASSED |

**7/7 passed** — all using genuine SDK `create_client()`, `send_message()`, `get_task()`, `cancel_task()` public APIs. Error cases verified via `pytest.raises(TaskNotFoundError)` and `pytest.raises(TaskNotCancelableError)`.

### Interop Direction B: Forge client → Python SDK server

| Test | Result |
|------|--------|
| `discoveryReturnsForgeCompatibleCard` | PASSED |
| `blockingSendMessageReturnsCompletedTask` | PASSED |
| `asyncSubmitPollAndCompletion` | PASSED |
| `cancelHoldTask` | PASSED |
| `cancelCompletedTaskIsRejected` | PASSED |
| `executorCrashIsProtocolFailureNotTransportFailure` | PASSED |
| `unknownTaskReturnsFailed` | PASSED |
| `shortBudgetReturnsStillRunningThenCollects` | PASSED |

**8/8 passed** — all using Forge `JsonRpcA2aClient` public API against running Python SDK server. `unknownTaskReturnsFailed` now also verifies remote error code `-32001` and reason `TASK_NOT_FOUND`.

---

## 6. Interoperability Matrix

| Direction | Operation | Public SDK API | Result | Evidence |
|-----------|-----------|----------------|--------|----------|
| SDK → Forge | Discovery | `A2ACardResolver.get_agent_card()` | PASSED | `test_discovery` |
| SDK → Forge | SendMessage (blocking) | `client.send_message()` | PASSED | `test_blocking_send_message` |
| SDK → Forge | GetTask | `client.get_task()` | PASSED | `test_get_unknown_task`, `test_cancel_*` |
| SDK → Forge | CancelTask | `client.cancel_task()` | PASSED | `test_cancel_hold_task`, `test_cancel_completed_task_rejected` |
| Forge → SDK | Discovery | `AgentCardDiscovery::fetch()` | PASSED | `discoveryReturnsForgeCompatibleCard` |
| Forge → SDK | SendMessage | `JsonRpcA2aClient::sendMessage()` | PASSED | `blockingSendMessageReturnsCompletedTask` |
| Forge → SDK | GetTask | `JsonRpcA2aClient::getTask()` | PASSED | `unknownTaskReturnsFailed`, `cancelHoldTask` |
| Forge → SDK | CancelTask | `JsonRpcA2aClient::cancelTask()` | PASSED | `cancelCompletedTaskIsRejected`, `cancelHoldTask` |

All operations use genuine public SDK/Forge APIs across real HTTP. No raw HTTP substitutes. No private SDK attribute access (e.g. `_card`, `_ensure_client`) is used in assertions.

---

## 7. Remaining Limitations

- **Async processing:** The Forge server is synchronous — `returnImmediately=true` tasks stay `SUBMITTED` and are not processed by background workers. This is a Forge server characteristic, not a protocol defect.
- **Streaming:** `SendStreamingMessage`/`SubscribeToTask` SSE streaming is not exercised in the Python SDK interop tests (SDK v1.4.1 `streaming=False` config).
- **FilePart/DataPart:** Not tested across the HTTP boundary — only `TextPart` is used in test scenarios.
- **Push notifications:** Not tested.

---

## 8. Git Commits

The following commits are on `origin/main`:

1. `fix(protocol): correct GetTask/CancelTask response serialization` — unwrap task field (Part 5)
2. `fix(client): support structured A2A error.data formats` — Forge `details[]` + Python SDK list (Part 5)
3. `test(interoperability): use genuine SDK APIs, add regression coverage` (Part 5)
4. `docs(audit): record protocol compatibility remediation` (Part 5)
5. `test(integration): clean up PHP and Python test configuration` (Part 5.1)
6. `test(integration): strengthen Python SDK error-path verification` (Part 5.2)

---

## 9. Final Git Working-Tree Status

All changes are committed and pushed. Generated Python artifacts (`__pycache__/`) are ignored via `.gitignore`. The `integration/python-sdk/php/composer.lock` is intentionally committed (un-ignored via `!` rule).