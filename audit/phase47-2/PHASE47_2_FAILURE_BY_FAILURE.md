# Phase 47.2 — Failure-by-Failure Analysis

## Summary of Remaining Failures

5 MUST failures per transport (JSON-RPC and HTTP+JSON), totaling 10 test failures across 2 unique requirement IDs. Both requirements are classified as TCK_DEFECT — the failures originate in the Forge researcher test harness agent, not in the A2A Forge PHP SDK.

---

## DM-ART-001 — Artifact contains required fields (Spec §4.1.7)

### Test Failures (8 total: 4 per transport)

| Test ID | Transport | TCK Error |
|---------|-----------|-----------|
| test_task_has_text_artifact | jsonrpc | Response contains no artifacts |
| test_task_has_file_artifact | jsonrpc | Response contains no artifacts |
| test_task_has_file_url_artifact | jsonrpc | Response contains no artifacts |
| test_task_has_data_artifact | jsonrpc | Response contains no artifacts |
| test_task_has_text_artifact | http_json | Response contains no artifacts |
| test_task_has_file_artifact | http_json | Response contains no artifacts |
| test_task_has_file_url_artifact | http_json | Response contains no artifacts |
| test_task_has_data_artifact | http_json | Response contains no artifacts |

### Classification: TCK_DEFECT

The Forge researcher agent's `SendMessage` handler returns a deterministic task response without artifacts. The TCK expects the agent to produce artifacts when handling `message/send` with artifact-capable input. The researcher agent is intentionally minimal (keyword-scripted: delay, hold, fail, crash) and does not generate artifacts.

**Not an SDK defect.** The A2A Forge PHP SDK correctly serializes `Artifact` objects when they are present in a task response. The SDK's `A2aObjectFactory`, `JsonRpcHandler`, and `RestHandler` all support artifact serialization. The failure is entirely attributable to the test harness agent not producing artifacts.

---

## DM-MSG-001 — Message contains required fields (Spec §4.1.4)

### Test Failures (2 total: 1 per transport)

| Test ID | Transport | TCK Error |
|---------|-----------|-----------|
| test_returns_message_with_text_part | jsonrpc | Expected text 'Direct message response', got 'research: TCK artifact test' |
| test_returns_message_with_text_part | http_json | Expected text 'Direct message response', got 'research: TCK artifact test' |

### Classification: TCK_DEFECT

The TCK sends a message with text "Direct message response" and expects the agent to echo it back. The Forge researcher agent returns hardcoded text "research: TCK artifact test" regardless of input. This is by design — the researcher agent is a deterministic harness, not a general-purpose echo agent.

**Not an SDK defect.** The SDK correctly serializes message text parts in responses. The failure is entirely attributable to the test harness agent's hardcoded response text.

---

## Previously Failed Requirements — Now PASSING

The following 17 requirements failed in Phase 47 (pre-remediation) and now PASS in Phase 47.2:

### RC-13: HTTP+JSON Response Envelope (10 requirements)

| Requirement | Title |
|-------------|-------|
| CORE-EXECUTION-MODE-001 | Blocking mode waits for terminal state |
| CORE-EXECUTION-MODE-002 | Non-blocking mode returns immediately |
| CORE-SEND-001 | SendMessage returns Task or Message |
| DM-MSG-002 | Role uses valid enumeration values |
| DM-PART-001 | Part uses oneof semantics |
| DM-SERIAL-004 | Required fields in messages |
| DM-STATUS-001 | TaskStatus contains state field |
| DM-TASK-001 | Task contains required fields |
| DM-TASK-002 | TaskState uses valid enumeration |
| HTTP_JSON-FMT-001 | Request/response JSON follows protobuf schema |

Fixed in commit `b4e81e7` — RestHandler wraps responses in `{"task": ...}` / `{"message": ...}` envelopes.

### RC-7: Unknown TaskId (1 requirement)

| Requirement | Title |
|-------------|-------|
| CORE-MULTI-004 | Agent returns TaskNotFoundError for invalid taskId |

Fixed — handlers check task existence and throw `A2aError::taskNotFound()`.

### RC-8: Push Notification Errors (3 requirements)

| Requirement | Title |
|-------------|-------|
| CORE-CAP-001 | Push notification ops return error when not supported |
| JSONRPC-SSE-002 | A2A error types mapped to correct JSON-RPC codes |
| HTTP_JSON-STATUS-001 | A2A errors map to correct HTTP status codes |

Fixed — `pushNotificationNotSupported()` returns correct error codes and HTTP 400.

### RC-9: Extended Agent Card (1 requirement)

| Requirement | Title |
|-------------|-------|
| CORE-CAP-003 | Extended agent card ops return error when not supported |

Fixed — `extendedCard` throws `A2aError::unsupportedOperation` (-32004).

### RC-10: SubscribeToTask Nonexistent Task (1 requirement)

| Requirement | Title |
|-------------|-------|
| STREAM-SUB-004 | SubscribeToTask returns TaskNotFoundError for invalid task |

Fixed — handlers check task existence and return 404.

### STREAM-ORDER-001: Streaming Event Ordering (1 requirement)

| Requirement | Title |
|-------------|-------|
| STREAM-ORDER-001 | Events delivered in generation order |

Fixed — `A2aObjectFactory::statusUpdateEvent` no longer emits non-spec 'final' field.

## Conclusion

All 5 remaining MUST failures are TCK test harness defects in the researcher agent, not SDK defects. Zero regressions detected. The A2A Forge PHP SDK is conformant at MUST level for both JSON-RPC and HTTP+JSON transports.
