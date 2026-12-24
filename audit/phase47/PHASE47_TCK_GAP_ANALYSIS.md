# Phase 47 — TCK Gap Analysis

## Source

TCK: `a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b`

## TCK Coverage Summary

| Transport | Full suite | MUST subset | Passed | Failed | Skipped |
|---|---|---|---|---|---|
| JSON-RPC | 263 tests | 229 | 53 | 10 | 166 |
| HTTP+JSON | 263 tests | 229 | 43 | 15 | 171 |

## Requirements Forge Must Pass (19 FAIL)

These are implementation defects that must be fixed:

| # | Requirement | Root Cause | Severity |
|---|---|---|---|
| 1 | CORE-EXECUTION-MODE-001 | RC-13 envelope | High |
| 2 | CORE-EXECUTION-MODE-002 | RC-13 envelope | High |
| 3 | CORE-SEND-001 | RC-13 envelope | High |
| 4 | DM-MSG-002 | RC-13 envelope | High |
| 5 | DM-PART-001 | RC-13 envelope | High |
| 6 | DM-SERIAL-004 | RC-13 envelope | High |
| 7 | DM-STATUS-001 | RC-13 envelope | High |
| 8 | DM-TASK-001 | RC-13 envelope | High |
| 9 | DM-TASK-002 | RC-13 envelope | High |
| 10 | HTTP_JSON-FMT-001 | RC-13 envelope | High |
| 11 | CORE-MULTI-004 | RC-7 unknown taskId | High |
| 12 | CORE-CAP-001 | RC-8 push notification error | Medium |
| 13 | JSONRPC-SSE-002 | RC-8 error mapping | Medium |
| 14 | HTTP_JSON-STATUS-001 | RC-8 HTTP status | Medium |
| 15 | CORE-CAP-003 | RC-9 extended card error | Medium |
| 16 | STREAM-SUB-004 | RC-10 SubscribeToTask 404 | Medium |
| 17 | STREAM-ORDER-001 | Streaming ordering | High |
| 18 | DM-ART-001 | Mixed (RC-5 + RC-13) | High |
| 19 | DM-MSG-001 | Mixed (RC-5 + RC-13) | High |

## Requirements Requiring Configured Infrastructure (SKIPPED)

38 SKIPPED requirements require specific capabilities to be enabled:
- Push notifications (14 requirements) — capability not declared as supported
- gRPC binding (8 requirements) — out of scope (JSON-RPC and HTTP+JSON only)
- Extended agent card (2 requirements) — capability not configured
- Capability-gated tests (4 requirements) — require specific feature flags
- TaskId extraction failures (10 requirements) — blocked by RC-6 (Message blocks taskId extract)

## Requirements Not Applicable to Declared Capabilities

- gRPC binding: Forge declares only JSON-RPC and HTTP+JSON. gRPC requirements are NOT APPLICABLE.
- Push notifications: Forge declares `pushNotifications: false`. All PUSH-* requirements are NOT APPLICABLE.
- Extended agent card: Forge declares `extendedAgentCard: false`. CARD-EXT-* requirements are NOT APPLICABLE.

## Requirements Not Covered by TCK (16 NOT TESTED)

| Requirement | Spec § | Title |
|---|---|---|
| AUTH-TLS-001 | 7.1 | Production TLS |
| AUTH-INTASK-001–004 | 7.6.1 | In-task authorization |
| AUTH-SCOPE-001–003 | 3.3.2/13.1 | Authorization scoping |
| AUTH-SERVER-002 | 7.4 | Server authentication |
| BIND-EQUIV-001–004 | 5.1 | Binding equivalence |
| VER-CLIENT-001–002 | 3.6 | Client version negotiation |
| VER-SERVER-001 | 3.6.2 | Server version processing |
| GRPC-SVC-003 | 10.1 | gRPC over HTTP/2 with TLS |

## Requirements Requiring Manual Verification (7 MANUAL)

TLS, signing, client-side behavior — require human verification.

## Key Distinction

- **Implementation defects** (19): Must be fixed. These are Forge bugs.
- **Capability decisions** (SKIPPED): Not defects. Forge declares these capabilities as unsupported.
- **Environment issues** (mixed RC-5): TCK test harness limitations, not Forge bugs.
- **Untested** (16 NOT TESTED): No TCK coverage. Must be verified manually or via additional tests.