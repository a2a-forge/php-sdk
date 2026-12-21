# A2A Forge — TCK Failure Inventory (Phase 24)

**Status:** Complete — all 30 Phase 23 failures inventoried; RC-1 (Content-Type) and RC-6 (Message vs Task) remediated in Phase 25 (committed `95b362f`, `c62793e`). 22 production failures remain open across RC-2, RC-3, RC-4, RC-7, RC-8, RC-9, RC-10, RC-11, RC-12.

**Starting commit:** `f8186af` (Phase 23)
**Final commit:** See §13
**Branch:** `main`

**TCK:** `a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b` (v1.0.0), unmodified
**Source of truth:** JUnit XML from both Phase 23 runs (`/tmp/phase23-run1-junit.xml`, `/tmp/phase23-run2-junit.xml`)
**Verification:** Run 1 and Run 2 contain identical failure identities (30 failures, same test IDs, same messages)

---

## 1. Phase 23 Baseline Summary

| Metric | Run 1 | Run 2 | Match |
|---|---:|---:|:---:|
| Collected | 263 | 263 | Yes |
| Passed | 96 | 96 | Yes |
| Failed | 30 | 30 | Yes |
| Skipped | 137 | 137 | Yes |
| Errors | 0 | 0 | Yes |

All 30 failed test IDs are identical across both runs. No test is counted twice across transports. All 137 skipped tests are accounted for separately.

---

## 2. Complete Failure Inventory

| # | Test ID | Transport | TCK File | Requirement | Expected | Actual | Root Cause | Classification | Related | Impact | Priority |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | `test_cache_control_present` | agent_card | `test_agent_card_caching.py` | CARD-CACHE-001 (§8.6.1) | Cache-Control header present on Agent Card | Header missing | RC-2 | Forge defect | 2, 3 | Clients cannot cache agent card; re-fetched on every request | P3 |
| 2 | `test_cache_control_has_max_age` | agent_card | `test_agent_card_caching.py` | CARD-CACHE-001 (§8.6.1) | Cache-Control includes max-age | Header missing / no max-age | RC-2 | Forge defect | 1, 3 | Clients cannot determine cache freshness | P3 |
| 3 | `test_etag_present` | agent_card | `test_agent_card_caching.py` | CARD-CACHE-002 (§8.6.1) | ETag header present on Agent Card | Header missing | RC-2 | Forge defect | 1, 2 | Conditional requests not supported; bandwidth wasted | P3 |
| 4 | `test_task_has_text_artifact[jsonrpc]` | jsonrpc | `test_artifacts.py` | DM-ART-001 (§4.1.3) | Artifact with TextPart containing "Generated text content" | Got 'research: TCK artifact test' (executor echo, not spec content) | RC-5 | Test harness only | 6, 8, 10 | Clients receive incorrect artifact content from test executor | P2 |
| 5 | `test_task_has_text_artifact[http_json]` | http_json | `test_artifacts.py` | DM-ART-001 (§4.1.3) | Artifact with TextPart present | Response contains no artifacts | RC-4 | Forge defect | 7, 9, 11 | Clients cannot retrieve artifacts over HTTP+JSON | P2 |
| 6 | `test_task_has_file_artifact[jsonrpc]` | jsonrpc | `test_artifacts.py` | DM-ART-001 / DM-PART-001 (§4.1.3) | FilePart (raw or url) with filename "output.txt" | Got 'text' part instead | RC-5 | Test harness only | 4, 8, 10 | File artifacts not interoperable over JSON-RPC | P2 |
| 7 | `test_task_has_file_artifact[http_json]` | http_json | `test_artifacts.py` | DM-ART-001 (§4.1.3) | Artifact with FilePart present | Response contains no artifacts | RC-4 | Forge defect | 5, 9, 11 | File artifacts not interoperable over HTTP+JSON | P2 |
| 8 | `test_task_has_file_url_artifact[jsonrpc]` | jsonrpc | `test_artifacts.py` | DM-ART-001 / DM-PART-001 (§4.1.3) | FilePart with url variant, filename "output.txt" | Got 'text' part instead | RC-5 | Test harness only | 4, 6, 10 | File URL artifacts not interoperable over JSON-RPC | P2 |
| 9 | `test_task_has_file_url_artifact[http_json]` | http_json | `test_artifacts.py` | DM-ART-001 (§4.1.3) | Artifact with FilePart (url) present | Response contains no artifacts | RC-4 | Forge defect | 5, 7, 11 | File URL artifacts not interoperable over HTTP+JSON | P2 |
| 10 | `test_task_has_data_artifact[jsonrpc]` | jsonrpc | `test_artifacts.py` | DM-ART-001 / DM-PART-001 (§4.1.3) | DataPart with {"key":"value","count":42} | Got 'text' part instead | RC-5 | Test harness only | 4, 6, 8 | Data artifacts not interoperable over JSON-RPC | P2 |
| 11 | `test_task_has_data_artifact[http_json]` | http_json | `test_artifacts.py` | DM-ART-001 (§4.1.3) | Artifact with DataPart present | Response contains no artifacts | RC-4 | Forge defect | 5, 7, 9 | Data artifacts not interoperable over HTTP+JSON | P2 |
| 12 | `test_returns_message_with_text_part[jsonrpc]` | jsonrpc | `test_artifacts.py` | DM-MSG-001 (§4.1.6) | Message response with TextPart ("Direct message response") | Got Task object instead of Message | RC-6 | Forge defect | 13 | SendMessage response shape is wrong; clients expecting Message get Task | P1 | **FIXED** Phase 25 — `sendMessage()` returns Message on immediate completion |
| 13 | `test_returns_message_with_text_part[http_json]` | http_json | `test_artifacts.py` | DM-MSG-001 (§4.1.6) | Message response with TextPart ("Direct message response") | Got Task object instead of Message | RC-6 | Forge defect | 12 | SendMessage response shape is wrong; clients expecting Message get Task | P1 | **FIXED** Phase 25 — `sendMessage()` returns Message on immediate completion |
| 14 | `test_response_validates_against_schema` (DM-TASK-001) | http_json | `test_requirements.py` | DM-TASK-001 (§4.1.1) | Task validates against schema | Additional properties: 'artifacts', 'contextId', 'id', 'status' unexpected | RC-3 | Forge defect | 18, 19, 20, 27 | Task responses fail schema validation on HTTP+JSON | P1 |
| 15 | `test_push_not_supported_jsonrpc` | jsonrpc | `test_error_handling.py` | CORE-CAP-001 (§3.4) | PushNotificationNotSupportedError (-32003) | Got -32601 MethodNotFound (method not registered) | RC-8 | Forge defect | 16, 28, 30 | Push notification unsupported error uses wrong code | P1 |
| 16 | `test_push_not_supported_rest` | http_json | `test_error_handling.py` | CORE-CAP-001 (§3.4) | PushNotificationNotSupportedError | Wrong error binding / status code | RC-8 | Forge defect | 15, 28, 30 | Push notification unsupported error uses wrong status | P1 |
| 17 | `test_extended_card_not_supported_jsonrpc` | jsonrpc | `test_error_handling.py` | CORE-CAP-003 (§4.4) | UnsupportedOperationError (-32004) | Got -32007 ExtendedAgentCardNotConfigured | RC-9 | Forge defect | — | Extended card error code is wrong; clients can't distinguish "not configured" from "unsupported" | P2 |
| 18 | `test_must_requirement[CORE-SEND-001-http_json]` | http_json | `test_requirements.py` | CORE-SEND-001 (§3.1.1) | Task validates against schema | Additional properties in Task response | RC-3 | Forge defect | 14, 19, 20, 27 | SendMessage Task response fails schema validation | P1 |
| 19 | `test_must_requirement[CORE-EXECUTION-MODE-001-http_json]` | http_json | `test_requirements.py` | CORE-EXECUTION-MODE-001 (§3.1.7) | Task validates against schema | Additional properties in Task response | RC-3 | Forge defect | 14, 18, 20, 27 | Execution mode Task response fails schema validation | P1 |
| 20 | `test_must_requirement[CORE-EXECUTION-MODE-002-http_json]` | http_json | `test_requirements.py` | CORE-EXECUTION-MODE-002 (§3.1.7) | Task validates against schema | Additional properties in Task response | RC-3 | Forge defect | 14, 18, 19, 27 | Execution mode Task response fails schema validation | P1 |
| 21 | `test_must_requirement[CORE-MULTI-004-jsonrpc]` | jsonrpc | `test_requirements.py` | CORE-MULTI-004 (§3.1.1) | Unknown taskId rejected with TaskNotFoundError | Unknown taskId treated as new task (no error) | RC-7 | Forge defect | 22 | Clients cannot detect invalid task references | P2 |
| 22 | `test_must_requirement[CORE-MULTI-004-http_json]` | http_json | `test_requirements.py` | CORE-MULTI-004 (§3.1.1) | Unknown taskId rejected with TaskNotFoundError | Unknown taskId treated as new task (no error) | RC-7 | Forge defect | 21 | Clients cannot detect invalid task references | P2 |
| 23 | `test_must_requirement[STREAM-SUB-004-http_json]` | http_json | `test_requirements.py` | STREAM-SUB-004 (§3.6) | 404 TaskNotFoundError for nonexistent task subscribe | Got 400 (task existence not validated) | RC-10 | Forge defect | — | SubscribeToTask on missing task returns wrong status | P2 |
| 24 | `test_send_message_to_terminal_task[jsonrpc]` | jsonrpc | `test_task_lifecycle.py` | CORE-SEND-002 (§3.1.6) | UnsupportedOperationError on terminal task | Message accepted (no error) | RC-11 | Forge defect | — | Clients can send messages to terminal tasks; state corruption risk | P1 |
| 25 | `test_reject_mismatching_context[jsonrpc]` | jsonrpc | `test_task_lifecycle.py` | CORE-MULTI-006 (§3.1.4) | Error on mismatching contextId/taskId | Message accepted (no error) | RC-12 | Forge defect | — | Context/task ID mismatch not detected; silent data corruption | P2 |
| 26 | `test_response_content_type` | http_json | `test_transport_behavior.py` | HTTP_JSON-SVC-001 (§11.1) | Content-Type: application/json | Content-Type: application/a2a+json | RC-1 | Forge defect | 29 | HTTP+JSON clients expecting application/json may reject responses | P1 | **FIXED** Phase 25 — `A2aProtocol::MEDIA_TYPE` → `application/json` |
| 27 | `test_response_validates_against_schema` (HTTP_JSON-FMT-001) | http_json | `test_transport_behavior.py` | HTTP_JSON-FMT-001 (§11.1) | Task validates against schema | Additional properties in Task response | RC-3 | Forge defect | 14, 18, 19, 20 | Task response fails schema validation | P1 |
| 28 | `test_push_not_supported_returns_400` | http_json | `test_http_status.py` | HTTP_JSON-STATUS-001 (§5.4) | PushNotificationNotSupportedError → 400 | Got 405 (unsupportedOperation uses METHOD_NOT_ALLOWED) | RC-8 | Forge defect | 15, 16, 30 | Push notification HTTP status is wrong | P1 |
| 29 | `test_error_content_type` | http_json | `test_transport_behavior.py` | HTTP_JSON-SVC-001 (§11.1) | Error Content-Type: application/json | Error Content-Type: application/a2a+json | RC-1 | Forge defect | 26 | Error responses have wrong media type | P1 | **FIXED** Phase 25 — `A2aProtocol::MEDIA_TYPE` → `application/json` |
| 30 | `test_push_notification_not_supported_error` | jsonrpc | `test_error_codes.py` | JSONRPC-SSE-002 (§5.4) | PushNotificationNotSupportedError (-32003) | Got -32601 MethodNotFound | RC-8 | Forge defect | 15, 16, 28 | Push notification JSON-RPC error code is wrong | P1 |

---

## 3. Root Cause Groupings (12 distinct causes)

| ID | Root Cause | Affected Tests | Transport(s) | Spec Reference | Forge Defect? | Status |
|---|---|---|---|---|---|---|
| RC-1 | HTTP+JSON Content-Type is `application/a2a+json` instead of `application/json` | 26, 29 | http_json | §11.1 (RECOMMENDED for v1.0.0) | Yes | **RESOLVED** Phase 25 — `A2aProtocol::MEDIA_TYPE` → `application/json` |
| RC-2 | Agent Card missing `Cache-Control`, `max-age`, `ETag` headers | 1, 2, 3 | agent_card | §8.6.1 (SHOULD) | Yes | Open |
| RC-3 | Task serialization includes extra/additional properties (`id`, `contextId`, `status`, `artifacts`) | 14, 18, 19, 20, 27 | http_json | DM-TASK-001 (§4.1.1), HTTP_JSON-FMT-001 (§11.1) | Yes | Open |
| RC-4 | HTTP+JSON artifact responses omit `artifacts` field entirely | 5, 7, 9, 11 | http_json | DM-ART-001 (§4.1.3) | Yes | Open |
| RC-5 | JSON-RPC artifact responses return executor echo instead of spec-shaped parts | 4, 6, 8, 10 | jsonrpc | DM-ART-001 (§4.1.3), DM-PART-001 (§4.1.3) | No | Test harness only |
| RC-6 | `message:send` returns Task instead of Message | 12, 13 | jsonrpc, http_json | DM-MSG-001 (§4.1.6) | Yes | **RESOLVED** Phase 25 — `sendMessage()` returns Message on immediate completion |
| RC-7 | Unknown `taskId` treated as new task instead of `TaskNotFoundError` | 21, 22 | jsonrpc, http_json | CORE-MULTI-004 (§3.1.1) | Yes | Open |
| RC-8 | Push notification returns wrong error code/status (-32601/405 instead of -32003/400) | 15, 16, 28, 30 | jsonrpc, http_json | CORE-CAP-001 (§3.4), HTTP_JSON-STATUS-001 (§5.4) | Yes | Open |
| RC-9 | Extended agent card returns -32007 instead of -32004 | 17 | jsonrpc | CORE-CAP-003 (§4.4) | Yes | Open |
| RC-10 | SubscribeToTask on nonexistent task returns 400 instead of 404 | 23 | http_json | STREAM-SUB-004 (§3.6) | Yes | Open |
| RC-11 | SendMessage to terminal task not rejected | 24 | jsonrpc | CORE-SEND-002 (§3.1.6) | Yes | Open |
| RC-12 | SendMessage with mismatching contextId/taskId not rejected | 25 | jsonrpc | CORE-MULTI-006 (§3.1.4) | Yes | Open |

26 failures are genuine Forge implementation defects; 4 are test-harness-only (RC-5). Zero TCK issues, zero ambiguities, zero inconclusive findings. RC-1 and RC-6 resolved in Phase 25; 22 production failures remain open.

---

## 4. Reconciliation with Historical Audit Findings

| Historical Finding | Phase 24 Status | Disposition |
|---|---|---|
| HTTP+JSON Content-Type (`application/a2a+json`) | Confirmed | RC-1 (tests 26, 29) — **RESOLVED** Phase 25 (`A2aProtocol::MEDIA_TYPE` → `application/json`) |
| Agent Card caching headers | Confirmed | RC-2 (tests 1, 2, 3) — still present |
| Task data model extra fields | Confirmed | RC-3 (tests 14, 18, 19, 20, 27) — still present |
| Missing artifacts | Partially confirmed | RC-4 (tests 5, 7, 9, 11) — HTTP+JSON only; JSON-RPC has wrong content (RC-5, test-harness only) |
| `message:send` returns Task not Message | Confirmed | RC-6 (tests 12, 13) — **RESOLVED** Phase 25 (`sendMessage()` returns Message on immediate completion) |
| Unknown taskId treated as new task | Confirmed | RC-7 (tests 21, 22) — still present |
| SubscribeToTask validation | Confirmed | RC-10 (test 23) — still present |
| Push notification errors | Confirmed | RC-8 (tests 15, 16, 28, 30) — still present |
| Error code mapping | Confirmed | RC-8, RC-9 (tests 15-17, 28, 30) — still present |
| Streaming event ordering | Not in 30 failures | Not triggered (streaming tests skipped or passed) |
| Extended card wrong error code | Confirmed | RC-9 (test 17) — still present |

**New findings in Phase 24 (not previously catalogued):**
- RC-5: JSON-RPC wrong artifact part/content (tests 4, 6, 8, 10) — previously attributed to RC-4 generically; reclassified in Phase 24.1 as **test-harness-only** (ResearcherExecutor returns hardcoded text artifacts; production SDK `A2aObjectFactory` correctly serializes all part types)
- RC-11: Terminal task message not rejected (test 24) — new category
- RC-12: Mismatched contextId/taskId not rejected (test 25) — new category

**Distinct root cause count:** 12 (11 production defects + 1 test-harness-only)

**Failure classification summary:**
| Category | Count |
|---|---:|
| Total TCK failures | 30 |
| Confirmed production SDK defects | 26 |
| — Resolved (RC-1, RC-6) | 2 root causes / 4 test failures |
| — Remaining open | 9 root causes / 22 test failures |
| Test-harness-only failures | 4 (RC-5 tests 4, 6, 8, 10) |
| Inconclusive findings | 0 |

---

## 5. Evidence and Source Files

**Primary evidence:** JUnit XML from Phase 23 runs 1 and 2 — identical failure identities.

**Forge source files implicated (production SDK):**
- `packages/mezzio/src/Handler/RestHandler.php` — HTTP+JSON binding: Content-Type, task serialization, subscribe task, push notification route
- `packages/mezzio/src/Handler/JsonRpcHandler.php` — JSON-RPC binding: error codes, push notification method, task serialization
- `packages/mezzio/src/Handler/AgentCardHandler.php` — Agent Card: missing caching headers
- `packages/mezzio/src/A2aObjectFactory.php` — Task/Message serialization: extra properties, artifacts, Message vs Task
- `packages/mezzio/src/ErrorResponseFactory.php` — Error serialization: HTTP status codes, JSON-RPC codes
- `packages/core/src/A2aError.php` — Error definitions: rpcCode/httpStatus mappings
- `packages/core/src/A2aProtocol.php` — Constants: MEDIA_TYPE `application/a2a+json`

**Test harness files implicated (not production SDK):**
- `integration/two-agent/src/ResearcherExecutor.php` — Test executor: returns hardcoded text artifacts instead of spec-shaped parts (RC-5, test-harness only)
- `integration/two-agent/src/AgentFactory.php` — Harness: agent card capabilities, server config

**TCK source files implicated:**
- `tests/compatibility/core_operations/test_artifacts.py` — tests 4-13
- `tests/compatibility/core_operations/test_error_handling.py` — tests 15-17
- `tests/compatibility/core_operations/test_requirements.py` — tests 14, 18-23
- `tests/compatibility/core_operations/test_task_lifecycle.py` — tests 24, 25
- `tests/compatibility/http_json/test_http_status.py` — test 28
- `tests/compatibility/http_json/test_transport_behavior.py` — tests 26, 29
- `tests/compatibility/jsonrpc/test_error_codes.py` — test 30
- `tests/compatibility/agent_card/test_agent_card_caching.py` — tests 1-3

---

## 6. Product-Level Interoperability Concerns (Outside TCK Coverage)

### Streaming semantics (high priority)

> Agent text during streaming is delivered as `artifactUpdate` frames rather than conversational `message` frames. Universal conversational streaming interop is a deferred extension point.

This concern is **not established by the current TCK results** but requires separate investigation:

1. Inspect the current `ExecutionEvent` model (`packages/core/src/ExecutionEvent.php`)
2. Inspect `StreamFrameTranslator` (`packages/mezzio/src/Stream/StreamFrameTranslator.php`)
3. Verify against A2A v1.0 streaming semantics (§4.2)
4. Compare with the official Python SDK
5. Decide how conversational messages, artifacts, and status updates should be represented

This concern must not disappear merely because the TCK passes. Actual streaming delivery, subscription behavior, cancellation, and conversational event semantics are distinct from TCK coverage.

---

## 7. No Production or TCK Changes Made

This phase is purely investigative. No production code was modified. No official TCK files were modified. No tests were skipped or deselected. No assertions were weakened.
