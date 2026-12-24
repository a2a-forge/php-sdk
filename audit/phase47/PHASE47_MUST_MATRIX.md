# Phase 47 — MUST Requirement Matrix Summary

## Source

Full matrix: `audit/a2a-v1/tck/AUDIT-TCK-MUST-MATRIX.md` (Phase 26 baseline, 115 MUST requirements)

TCK: `a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b`

## Status Distribution

| Status | Count | Percentage |
|---|---:|---:|
| PASS | 35 | 30.4% |
| FAIL | 19 | 16.5% |
| SKIPPED | 38 | 33.0% |
| MANUAL | 7 | 6.1% |
| NOT TESTED | 16 | 13.9% |
| **Total** | **115** | **100%** |

## Failing Requirements (19) — Root Cause Analysis

### RC-13: HTTP+JSON response envelope not wrapped (10 requirements, httpjson only)

| Requirement | Spec § | Title | Transport |
|---|---|---|---|
| CORE-EXECUTION-MODE-001 | 3.2.2 | Blocking mode waits for terminal state | httpjson |
| CORE-EXECUTION-MODE-002 | 3.2.2 | Non-blocking mode returns immediately | httpjson |
| CORE-SEND-001 | 3.1.1 | SendMessage returns Task or Message | httpjson |
| DM-MSG-002 | 4.1.5 | Role uses valid enumeration values | httpjson |
| DM-PART-001 | 4.1.6 | Part uses oneof semantics | httpjson |
| DM-SERIAL-004 | 5.7 | Required fields in messages | httpjson |
| DM-STATUS-001 | 4.1.2 | TaskStatus contains state field | httpjson |
| DM-TASK-001 | 4.1.1 | Task contains required fields | httpjson |
| DM-TASK-002 | 4.1.3 | TaskState uses valid enumeration | httpjson |
| HTTP_JSON-FMT-001 | 11.4 | Request/response JSON follows protobuf schema | httpjson |

**Root cause**: Forge's REST handlers return flat Task/Message bodies instead of wrapped `{"task": {...}}` / `{"message": {...}}` envelopes. JSON-RPC correctly wraps and passes these requirements.

### RC-7: Unknown taskId treated as new task (1 requirement, both transports)

| Requirement | Spec § | Title |
|---|---|---|
| CORE-MULTI-004 | 3.4.2 | Agent returns TaskNotFoundError for invalid taskId |

**Root cause**: Forge creates a new task instead of returning TaskNotFoundError.

### RC-8: Push-notification error mapping (3 requirements, both transports)

| Requirement | Spec § | Title |
|---|---|---|
| CORE-CAP-001 | 3.3.4 | Push notification ops return error when not supported |
| JSONRPC-SSE-002 | 5.4 | A2A error types mapped to correct JSON-RPC codes |
| HTTP_JSON-STATUS-001 | 5.4 | A2A errors map to correct HTTP status codes |

**Root cause**: `pushNotificationNotSupported()` uses HTTP 400 instead of AIP-193 status code.

### RC-9: Extended agent card error (1 requirement, jsonrpc only)

| Requirement | Spec § | Title |
|---|---|---|
| CORE-CAP-003 | 3.3.4 | Extended agent card ops return error when not supported |

**Root cause**: Returns -32007 instead of -32004.

### RC-10: SubscribeToTask nonexistent task (1 requirement, httpjson only)

| Requirement | Spec § | Title |
|---|---|---|
| STREAM-SUB-004 | 3.1.6 | SubscribeToTask returns TaskNotFoundError for invalid task |

**Root cause**: Returns 400 instead of 404.

### STREAM-ORDER-001: Streaming event ordering (1 requirement, both transports)

| Requirement | Spec § | Title |
|---|---|---|
| STREAM-ORDER-001 | 3.5.2 | Events delivered in generation order |

**Root cause**: Event ordering/shape mismatch in streaming.

### Mixed: RC-5 + RC-13 (2 requirements, both transports)

| Requirement | Spec § | Title |
|---|---|---|
| DM-ART-001 | 4.1.7 | Artifact contains required fields |
| DM-MSG-001 | 4.1.4 | Message contains required fields |

**Root cause**: TCK test harness text echo mismatch + RC-13 envelope defect.

## SKIPPED Requirements (38)

Capability-gated: push notifications disabled, gRPC out of scope, extended agent card not configured, taskId extraction failures (RC-6 Message blocks taskId extract).

## MANUAL Requirements (7)

TLS, signing, client-side behavior — require human verification.

## NOT TESTED Requirements (16)

No TCK coverage: AUTH-* (8), BIND-EQUIV-* (4), VER-* (3), GRPC-SVC-003 (1).