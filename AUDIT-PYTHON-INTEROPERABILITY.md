# A2A Forge — Official A2A Python SDK Interoperability Audit & Remediation

**Phase 18 Part 5.3** — Canonical A2A v1.0 JSON-RPC error serialization
**Status:** Complete — Forge emits canonical A2A v1.0 JSON-RPC errors on the wire
**Python SDK:** `github.com/a2aproject/a2a-python`, v1.4.1 (`a2a-sdk` on PyPI, Apache-2.0, Google LLC)
**A2A Forge:** `/Users/angelobono/Projekte/mona/a2a-forge/` (branch `main`, commit `547b8b5`)
**Test location:** `integration/python-sdk/`

---

## 1. Confirmed Root Causes

Four confirmed protocol compatibility defects were identified and fixed:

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

**Protocol requirement (A2A v1.0, spec 9.5):** JSON-RPC `error.data` is a canonical array of ProtoJSON Any detail objects. A `google.rpc.ErrorInfo` detail carries `@type`, `reason`, `domain`, and optional `metadata`. The nested `details`-wrapped form is a Forge-specific legacy representation retained solely for backward compatibility; it is not the canonical JSON-RPC format.

**Fix:** `packages/client/src/JsonRpcA2aClient.php` — rewrote `remoteErrorReason()` so that:
- Canonical format: `error.data` is a list of detail objects; only entries whose `@type` matches `ERROR_INFO_TYPE` are accepted as `google.rpc.ErrorInfo`.
- Legacy Forge format: `error.data.details[0].reason` is still parsed, but documented as backward compatibility only.

### Defect 3: Python tests used raw HTTP instead of SDK calls

**Root cause:** Part 3 tests bypassed the Python SDK's `get_task()` and `cancel_task()` methods with raw `httpx` requests because Defect 1 made the SDK methods return empty `Task` objects.

**Fix:** After fixing Defect 1, replaced raw `httpx` JSON-RPC calls in `forge_as_server.py` with genuine SDK calls: `client.get_task(ParseDict(...))` and `client.cancel_task(ParseDict(...))`.

### Defect 4: Forge server embeds REST google.rpc.Status in JSON-RPC error.data

**Root cause:** `ErrorResponseFactory::toJsonRpcError()` assigned `$this->toStatusBody($error)['error']` (the full REST `google.rpc.Status` object with `code`, `status`, `message`, `details`) as JSON-RPC `error.data`. Per A2A v1.0 spec 9.5, JSON-RPC `error.data` must be an array of ProtoJSON Any detail objects — not a REST status wrapper.

**Protocol requirement (A2A v1.0, spec 9.5):** JSON-RPC error structure:
- `error.code`: numeric JSON-RPC error code
- `error.message`: human-readable message
- `error.data`: array of ProtoJSON Any detail objects

For A2A-specific errors (-32001 to -32099), `error.data` MUST contain a `google.rpc.ErrorInfo` object with `@type`, `reason`, `domain`, and optional `metadata`. Standard JSON-RPC errors (-32700 to -32603) emit an empty `data` array.

**Before (incorrect):**
```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "error": {
    "code": -32001,
    "message": "The specified task ID does not exist or is not accessible: missing-task",
    "data": {
      "code": 404,
      "status": "NOT_FOUND",
      "message": "The specified task ID does not exist or is not accessible: missing-task",
      "details": [{"@type": "...", "reason": "TASK_NOT_FOUND", ...}]
    }
  }
}
```

**After (canonical):**
```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "error": {
    "code": -32001,
    "message": "The specified task ID does not exist or is not accessible: missing-task",
    "data": [
      {
        "@type": "type.googleapis.com/google.rpc.ErrorInfo",
        "reason": "TASK_NOT_FOUND",
        "domain": "a2a-protocol.org",
        "metadata": {"taskId": "missing-task"}
      }
    ]
  }
}
```

**Fix:** `packages/mezzio/src/ErrorResponseFactory.php` — `toJsonRpcError()` now builds `error.data` as a list of ErrorInfo detail objects for A2A-specific errors, and an empty array for standard JSON-RPC errors. A shared `errorData()` helper constructs the ErrorInfo detail without coupling REST and JSON-RPC envelopes. `toStatusBody()` remains unchanged for the REST binding.

**Client:** `packages/client/src/JsonRpcA2aClient.php` — `remoteErrorReason()` updated to validate `@type` matches `ERROR_INFO_TYPE` before accepting a reason from a canonical detail array. Legacy nested Forge format (`error.data.details[]`) retained as documented backward compatibility.

---

## 2. Production Files Changed

| File | Change |
|------|--------|
| `packages/mezzio/src/Handler/JsonRpcHandler.php` | `GetTask` and `CancelTask` return bare task fields instead of `{'task': ...}` wrapper |
| `packages/mezzio/src/ErrorResponseFactory.php` | `toJsonRpcError()` produces canonical JSON-RPC `error.data` array of ErrorInfo detail objects; `toStatusBody()` unchanged for REST |
| `packages/client/src/JsonRpcA2aClient.php` | `remoteErrorReason()` validates `@type` before accepting canonical ErrorInfo; legacy nested format retained as backward compatibility |
| `integration/python-sdk/python/client/forge_as_server.py` | Replaced raw `httpx` calls with genuine SDK `get_task()`/`cancel_task()`; removed broad `except A2AError` that converted exceptions into synthetic results; `TaskNotFoundError` imported for polling loop |

---

## 3. Test Files Changed

| File | Change |
|------|--------|
| `packages/mezzio/tests/Handler/JsonRpcHandlerTest.php` | Updated `GetTask`/`CancelTask` assertions to bare task format; added 7 canonical JSON-RPC error tests: missing task ErrorInfo detail, non-cancelable task ErrorInfo detail, extended agent card ErrorInfo detail, standard JSON-RPC errors have empty data array (parse error, invalid request, method not found, invalid params) |
| `packages/client/tests/JsonRpcA2aClientTest.php` | Added canonical ErrorInfo array parsing tests: reason extraction, unknown `@type` yields no reason, missing `@type` yields no reason; updated unknown `@type` test to expect no reason |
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
| `packages/client` | 123 | 427 | OK |
| `packages/mezzio` | 196 | 791 | OK |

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
7. `fix(protocol): canonical A2A v1.0 JSON-RPC error serialization` — error.data as ErrorInfo detail array (Part 5.3)

---

## 9. Final Git Working-Tree Status

All changes are committed and pushed. Generated Python artifacts (`__pycache__/`) are ignored via `.gitignore`. The `integration/python-sdk/php/composer.lock` is intentionally committed (un-ignored via `!` rule).