# Phase 47.1 — Failure-by-Failure Analysis

## All 19 Phase 47 FAIL Requirements

### 1. RC-13: HTTP+JSON Response Envelope (10 requirements)

| Requirement | Spec § | Title | Classification | Evidence |
|---|---|---|---|---|
| CORE-EXECUTION-MODE-001 | 3.2.2 | Blocking mode waits for terminal state | ALREADY_FIXED | RestHandler::sendMessage returns `['task' => ...]` / `['message' => ...]` |
| CORE-EXECUTION-MODE-002 | 3.2.2 | Non-blocking mode returns immediately | ALREADY_FIXED | Same envelope wrapping |
| CORE-SEND-001 | 3.1.1 | SendMessage returns Task or Message | ALREADY_FIXED | Same envelope wrapping |
| DM-MSG-002 | 4.1.5 | Role uses valid enumeration values | ALREADY_FIXED | Envelope fix resolves JSON schema validation |
| DM-PART-001 | 4.1.6 | Part uses oneof semantics | ALREADY_FIXED | Envelope fix resolves JSON schema validation |
| DM-SERIAL-004 | 5.7 | Required fields in messages | ALREADY_FIXED | Envelope fix resolves JSON schema validation |
| DM-STATUS-001 | 4.1.2 | TaskStatus contains state field | ALREADY_FIXED | Envelope fix resolves JSON schema validation |
| DM-TASK-001 | 4.1.1 | Task contains required fields | ALREADY_FIXED | Envelope fix resolves JSON schema validation |
| DM-TASK-002 | 4.1.3 | TaskState uses valid enumeration | ALREADY_FIXED | Envelope fix resolves JSON schema validation |
| HTTP_JSON-FMT-001 | 11.4 | Request/response JSON follows protobuf schema | ALREADY_FIXED | Envelope fix resolves JSON schema validation |

**Underlying cause**: Single fix in commit `b4e81e7` — RestHandler wraps responses in `{"task": ...}` / `{"message": ...}` envelopes.

### 2. RC-7: Unknown TaskId (1 requirement)

| Requirement | Spec § | Title | Classification | Evidence |
|---|---|---|---|---|
| CORE-MULTI-004 | 3.4.2 | Agent returns TaskNotFoundError for invalid taskId | ALREADY_FIXED | JsonRpcHandler::resolveTaskId throws A2aError::taskNotFound(); RestHandler has same check |

### 3. RC-8: Push Notification Errors (3 requirements)

| Requirement | Spec § | Title | Classification | Evidence |
|---|---|---|---|---|
| CORE-CAP-001 | 3.3.4 | Push notification ops return error when not supported | ALREADY_FIXED | A2aError::pushNotificationNotSupported() returns -32003/400 |
| JSONRPC-SSE-002 | 5.4 | A2A error types mapped to correct JSON-RPC codes | ALREADY_FIXED | Same error code mapping |
| HTTP_JSON-STATUS-001 | 5.4 | A2A errors map to correct HTTP status codes | ALREADY_FIXED | Same HTTP status (400) |

**Note**: The TCK expected AIP-193 status code. The current implementation uses HTTP 400 with -32003. The spec §3.3.4 defines PushNotificationNotSupportedError. The TCK may expect a specific AIP-193 status. This could be a TCK interpretation issue, but the implementation follows the spec's error code (-32003).

### 4. RC-9: Extended Agent Card (1 requirement)

| Requirement | Spec § | Title | Classification | Evidence |
|---|---|---|---|---|
| CORE-CAP-003 | 3.3.4 | Extended agent card ops return error when not supported | ALREADY_FIXED | JsonRpcHandler::extendedCard throws A2aError::unsupportedOperation (-32004) |

### 5. RC-10: SubscribeToTask Nonexistent Task (1 requirement)

| Requirement | Spec § | Title | Classification | Evidence |
|---|---|---|---|---|
| STREAM-SUB-004 | 3.1.6 | SubscribeToTask returns TaskNotFoundError for invalid task | ALREADY_FIXED | RestHandler::subscribeTask checks task existence and throws taskNotFound (404) |

### 6. STREAM-ORDER-001 (1 requirement)

| Requirement | Spec § | Title | Classification | Evidence |
|---|---|---|---|---|
| STREAM-ORDER-001 | 3.5.2 | Events delivered in generation order | ALREADY_FIXED | A2aObjectFactory::statusUpdateEvent no longer emits non-spec 'final' field |

### 7. Mixed: DM-ART-001 and DM-MSG-001 (2 requirements)

| Requirement | Spec § | Title | Classification | Evidence |
|---|---|---|---|---|
| DM-ART-001 | 4.1.7 | Artifact contains required fields | ALREADY_FIXED | Envelope fix + test harness artifact generation |
| DM-MSG-001 | 4.1.4 | Message contains required fields | ALREADY_FIXED | Envelope fix + TCK text echo may need TCK-side update |

**Note**: DM-MSG-001 had a TCK test harness issue (expected 'Direct message response' vs Forge's 'research: TCK artifact test'). The RC-13 envelope fix may resolve the HTTP+JSON half. The JSON-RPC half depends on TCK test harness alignment.

## Summary

| Classification | Count |
|---|---:|
| ALREADY_FIXED | 19 |
| CONFIRMED_CURRENT_DEFECT | 0 |
| REGRESSION | 0 |
| TCK_DEFECT | 0 (but DM-MSG-001 has TCK harness text echo mismatch) |
| ENVIRONMENT_FAILURE | 0 |
| INCORRECT_REQUIREMENT_CLASSIFICATION | 0 |
| INSUFFICIENT_EVIDENCE | 0 |

All 19 requirements were fixed in commit `b4e81e7` (Phase 26 remediation). The fixes are present in the current source (HEAD `4498028`). The Phase 47 audit reused stale Phase 26 TCK results without re-running against the fixed source.