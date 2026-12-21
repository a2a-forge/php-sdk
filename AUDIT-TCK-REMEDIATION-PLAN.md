# A2A Forge — TCK Remediation Plan (Phase 24/25)

**Status:** Partially complete — RC-1 (Content-Type) and RC-6 (Message vs Task) remediated and committed in Phase 25. Remaining root causes open.

**Starting commit:** `f8186af` (Phase 23)
**Branch:** `main`

**TCK:** `a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b` (v1.0.0)

**Source:** `AUDIT-TCK-FAILURE-INVENTORY.md` (30 failures, 12 root causes; RC-1 and RC-6 resolved)

---

## 1. Prioritized Root-Cause Backlog

| Priority | Root Cause | Affected Tests | Transport(s) | Tests Blocked | Spec | Status |
|---|---|---|---|---|---|---|
| **P0** | RC-6: `message:send` returns Task instead of Message | 12, 13 | jsonrpc, http_json | 2 | DM-MSG-001 (§4.1.6) | **RESOLVED** Phase 25 — committed `c62793e` |
| **P0** | RC-1: HTTP+JSON Content-Type `application/a2a+json` instead of `application/json` | 26, 29 | http_json | 2 | §11.1 | **RESOLVED** Phase 25 — committed `95b362f` |
| **P1** | RC-3: Task serialization includes extra/additional properties | 14, 18, 19, 20, 27 | http_json | 5 | DM-TASK-001 (§4.1.1), HTTP_JSON-FMT-001 (§11.1) | Open |
| **P1** | RC-11: SendMessage to terminal task not rejected | 24 | jsonrpc | 1 | CORE-SEND-002 (§3.1.6) | Open |
| **P1** | RC-8: Push notification wrong error code/status (-32601/405 instead of -32003/400) | 15, 16, 28, 30 | jsonrpc, http_json | 4 | CORE-CAP-001 (§3.4), HTTP_JSON-STATUS-001 (§5.4) | Open |
| **P2** | RC-4: HTTP+JSON artifact responses omit `artifacts` | 5, 7, 9, 11 | http_json | 4 | DM-ART-001 (§4.1.3) | Open |
| **P2** | RC-7: Unknown `taskId` treated as new task instead of `TaskNotFoundError` | 21, 22 | jsonrpc, http_json | 2 | CORE-MULTI-004 (§3.1.1) | Open |
| **P2** | RC-9: Extended agent card returns -32007 instead of -32004 | 17 | jsonrpc | 1 | CORE-CAP-003 (§4.4) | Open |
| **P2** | RC-10: SubscribeToTask on nonexistent task returns 400 instead of 404 | 23 | http_json | 1 | STREAM-SUB-004 (§3.6) | Open |
| **P2** | RC-12: SendMessage with mismatching contextId/taskId not rejected | 25 | jsonrpc | 1 | CORE-MULTI-006 (§3.1.4) | Open |
| **P3** | RC-2: Agent Card missing `Cache-Control`, `max-age`, `ETag` | 1, 2, 3 | agent_card | 3 | §8.6.1 (SHOULD) | Open |

**Totals:** 11 production root causes + 1 test-harness root cause, 26 production failures + 4 test-harness failures, P0=2 (both resolved), P1=3 (open), P2=5 (open), P3=1 (open)

---

## 2. Detailed Remediation Items

### RC-1 — HTTP+JSON Content-Type (P0) — RESOLVED

**Specification:** A2A v1.0 §11.1 — HTTP+JSON responses SHOULD use `application/json` for spec 1.0.0. `application/a2a+json` is the 1.0.1 media type. Forge declares `protocolVersion: "1.0"` but emits `application/a2a+json`.

**Fix applied (Phase 25, commit `95b362f`):** Changed `A2aProtocol::MEDIA_TYPE` from `'application/a2a+json'` to `'application/json'`. This affects `RestHandler::json()` and `RestHandler::error()` which both use `A2aProtocol::MEDIA_TYPE` for Content-Type. `AgentCardHandler` also uses `MEDIA_TYPE`.

**Affected files:**
- `packages/core/src/A2aProtocol.php:19` — `MEDIA_TYPE` constant
- `packages/mezzio/src/Handler/RestHandler.php:391,398` — Content-Type header
- `packages/mezzio/src/Handler/AgentCardHandler.php:79` — Content-Type header

**Regression tests:** `test_response_content_type`, `test_error_content_type`, `test_agent_card_retrievable`

**Compatibility risk:** Low — `application/json` is more widely accepted than `application/a2a+json`. No public API change.

**Verification:** All mezzio tests pass (200 tests, 816 assertions). All core tests pass (212 tests, 17224 assertions). PHP syntax check passes on all changed files.

---

### RC-6 — message:send Returns Task Instead of Message (P0) — RESOLVED

**Specification:** A2A v1.0 §4.1.6 — `message:send` MUST return a `Message` object (not a `Task`) when the operation completes successfully. Forge returned `taskFromRecord()` / `taskFromExecutionResult()` which produce Task-shaped objects.

**Fix applied (Phase 25, commit `c62793e`):** In `RestHandler::sendMessage()` and `JsonRpcHandler::sendMessage()`, when the task completes without `returnImmediately`, return a `Message` object (using `A2aObjectFactory::wireMessage()` / `agentMessage()`) instead of a `Task`. The Message contains the agent's response text as a text part, with `taskId` set on the Message.

**Affected files:**
- `packages/mezzio/src/Handler/RestHandler.php` — `sendMessage()` returns Message on immediate completion
- `packages/mezzio/src/Handler/JsonRpcHandler.php` — `sendMessage()` returns `['message' => ...]` on immediate completion
- `packages/mezzio/tests/Handler/RestHandlerTest.php` — updated tests expecting `message`/`taskId` shape
- `packages/mezzio/tests/Handler/JsonRpcHandlerTest.php` — updated tests expecting `message`/`taskId` shape
- `packages/mezzio/tests/Handler/AgentCardHandlerTest.php` — updated to use `A2aProtocol::MEDIA_TYPE`
- `packages/mezzio/tests/Stream/StreamAuthorizationBoundaryTest.php` — updated for Message-shaped response

**Regression tests:** `test_returns_message_with_text_part[jsonrpc]`, `test_returns_message_with_text_part[http_json]`

**Compatibility risk:** Medium — changes response shape for `message:send`. Clients expecting Task will break, but this is spec-correct.

**Verification:** All mezzio tests pass (200 tests, 816 assertions). All core tests pass (212 tests, 17224 assertions). PHP syntax check passes on all changed files.

---

### RC-3 — Task Extra/Additional Properties (P1)

**Specification:** A2A v1.0 DM-TASK-001 (§4.1.1) — Task schema does not allow additional properties beyond the defined set. Forge's `taskFromRecord()` and `taskFromExecutionResult()` always include `id`, `contextId`, `status` at the top level, plus conditionally `artifacts`. The TCK schema rejects some of these as additional properties in certain response contexts.

**Proposed fix:** Review `A2aObjectFactory::taskFromRecord()` and `taskFromExecutionResult()` to ensure only spec-defined fields are emitted, and that `artifacts` is only included when appropriate per response context. May need to conditionally exclude fields based on the response type.

**Affected files:**
- `packages/mezzio/src/A2aObjectFactory.php:87-118` — `taskFromRecord()`
- `packages/mezzio/src/A2aObjectFactory.php:39-75` — `taskFromExecutionResult()`

**Regression tests:** `test_response_validates_against_schema` (DM-TASK-001), `test_must_requirement[CORE-SEND-001-http_json]`, `test_must_requirement[CORE-EXECUTION-MODE-001-http_json]`, `test_must_requirement[CORE-EXECUTION-MODE-002-http_json]`, `test_response_validates_against_schema` (HTTP_JSON-FMT-001)

**Compatibility risk:** Medium — removing fields from Task responses may break clients that depend on them.

---

### RC-11 — SendMessage to Terminal Task Not Rejected (P1)

**Specification:** A2A v1.0 §3.1.6 CORE-SEND-002 — `SendMessage` to a terminal task MUST return `UnsupportedOperationError`. Forge accepts the message without checking task state.

**Proposed fix:** In `RestHandler::sendMessage()` and `JsonRpcHandler::sendMessage()`, when a `taskId` is provided and the existing task is in a terminal state, throw `A2aError::unsupportedOperation()` before processing.

**Affected files:**
- `packages/mezzio/src/Handler/RestHandler.php:157-169` — `sendMessage()`
- `packages/mezzio/src/Handler/JsonRpcHandler.php:150-166` — `sendMessage()`

**Regression tests:** `test_send_message_to_terminal_task[jsonrpc]`

**Compatibility risk:** Low — enforces existing spec requirement.

---

### RC-8 — Push Notification Wrong Error Code/Status (P1)

**Specification:** A2A v1.0 §3.4 CORE-CAP-001 — Push notification operations on unsupported agents MUST return `PushNotificationNotSupportedError` (-32003 JSON-RPC, 400 HTTP). Forge returns:
- JSON-RPC: `-32601` (method not found — `createPushNotificationConfig` not registered)
- HTTP: `405` (from `unsupportedOperation()` which uses METHOD_NOT_ALLOWED)

**Proposed fix:**
1. JSON-RPC: Register `CreatePushNotificationConfig` method in `JsonRpcHandler::dispatch()` that throws `A2aError::pushNotificationNotSupported()` (rpcCode -32003).
2. HTTP: Change `RestHandler::route()` push notification path to throw `A2aError::pushNotificationNotSupported()` (httpStatus 400) instead of `unsupportedOperation()` (httpStatus 405).

**Affected files:**
- `packages/mezzio/src/Handler/JsonRpcHandler.php:135-144` — `dispatch()` match statement
- `packages/mezzio/src/Handler/RestHandler.php:129-131` — push notification route
- `packages/core/src/A2aError.php:60-69` — `pushNotificationNotSupported()` already exists with correct codes

**Regression tests:** `test_push_not_supported_jsonrpc`, `test_push_not_supported_rest`, `test_push_not_supported_returns_400`, `test_push_notification_not_supported_error`

**Compatibility risk:** Low — error code correction only.

---

### RC-4 — HTTP+JSON Missing Artifacts (P2)

**Specification:** A2A v1.0 DM-ART-001 (§4.1.3) — Task artifacts must be present when the task is completed and produces artifacts.

**Proposed fix:** Investigate why `extract_artifacts` finds no artifacts in HTTP+JSON responses. The `taskFromExecutionResult()` and `taskFromRecord()` methods do include `artifacts` when state is Completed. The issue may be in how the HTTP+JSON client extracts artifacts versus JSON-RPC.

**Affected files:**
- `packages/mezzio/src/A2aObjectFactory.php` — artifact serialization
- `packages/mezzio/src/Handler/RestHandler.php` — response serialization

**Regression tests:** `test_task_has_text_artifact[http_json]`, `test_task_has_file_artifact[http_json]`, `test_task_has_file_url_artifact[http_json]`, `test_task_has_data_artifact[http_json]`

**Compatibility risk:** Low — adding missing artifacts.

---

### RC-5 — JSON-RPC Wrong Artifact Part/Content (Test Harness Only, Not Production)

**Specification:** A2A v1.0 DM-ART-001 (§4.1.3), DM-PART-001 (§4.1.3) — Artifacts must use oneof part semantics (text, file, or data).

**Classification:** Test-harness-only failure, NOT a production SDK defect.

**Evidence:** The `ResearcherExecutor` (`integration/two-agent/src/ResearcherExecutor.php:102-107`) is a test-harness double that always returns artifacts with `text` parts, regardless of what the TCK requests:
```php
artifacts: [[
    'artifactId' => $taskId,
    'name' => 'result',
    'parts' => [['text' => 'research: ' . $input]],
]],
```
The production SDK's `A2aObjectFactory::taskFromExecutionResult()` (`packages/mezzio/src/A2aObjectFactory.php`) correctly serializes whatever artifacts the executor provides, including file and data parts. No production serialization path was found to be defective.

**Impact on TCK results:** 4 JSON-RPC artifact tests fail because the test fixture executor doesn't produce the requested artifact types (file, data, or specific text content). These failures disappear when a production agent provides proper artifacts.

**Remediation:** None required in production SDK. The `ResearcherExecutor` test fixture could be enhanced to return spec-shaped parts based on input message content, but this is test infrastructure only.

**Affected files:**
- `integration/two-agent/src/ResearcherExecutor.php:102-107` — hardcoded text artifacts (test harness only)

**Regression tests:** `test_task_has_text_artifact[jsonrpc]`, `test_task_has_file_artifact[jsonrpc]`, `test_task_has_file_url_artifact[jsonrpc]`, `test_task_has_data_artifact[jsonrpc]`

**Compatibility risk:** None — test infrastructure only. Production code unaffected.

---

### RC-7 — Unknown taskId Treated as New Task (P2)

**Specification:** A2A v1.0 §3.1.1 CORE-MULTI-004 — An unknown client-provided `taskId` MUST be rejected with `TaskNotFoundError`. Forge's `resolveTaskId()` treats unknown IDs as new tasks.

**Proposed fix:** In `RestHandler::resolveTaskId()` and `JsonRpcHandler::resolveTaskId()`, when a `taskId` is provided but doesn't exist in the store, throw `A2aError::taskNotFound()` instead of generating a new ID.

**Affected files:**
- `packages/mezzio/src/Handler/RestHandler.php:284-294` — `resolveTaskId()`
- `packages/mezzio/src/Handler/JsonRpcHandler.php:334-344` — `resolveTaskId()`

**Regression tests:** `test_must_requirement[CORE-MULTI-004-jsonrpc]`, `test_must_requirement[CORE-MULTI-004-http_json]`

**Compatibility risk:** Medium — clients that rely on server-assigned IDs for unknown taskIds will break. But this is spec-correct.

---

### RC-9 — Extended Agent Card Wrong Error Code (P2)

**Specification:** A2A v1.0 §4.4 CORE-CAP-003 — `GetExtendedAgentCard` on unsupported agents MUST return `UnsupportedOperationError` (-32004). Forge returns `ExtendedAgentCardNotConfiguredError` (-32007).

**Proposed fix:** Change `JsonRpcHandler::extendedCard()` (line 288-289) to throw `A2aError::unsupportedOperation()` instead of `A2aError::extendedAgentCardNotConfigured()`.

**Affected files:**
- `packages/mezzio/src/Handler/JsonRpcHandler.php:286-289` — `extendedCard()`

**Regression tests:** `test_extended_card_not_supported_jsonrpc`

**Compatibility risk:** Low — error code correction only.

---

### RC-10 — SubscribeToTask Nonexistent Task Returns 400 (P2)

**Specification:** A2A v1.0 §3.6 STREAM-SUB-004 — `SubscribeToTask` on a nonexistent task MUST return `TaskNotFoundError` (404). Forge's `subscribeTask()` doesn't validate task existence before subscribing.

**Proposed fix:** In `RestHandler::subscribeTask()`, check if the task exists in the store before calling `startForSubscribe()`. If not found, throw `A2aError::taskNotFound()`.

**Affected files:**
- `packages/mezzio/src/Handler/RestHandler.php:189-198` — `subscribeTask()`

**Regression tests:** `test_must_requirement[STREAM-SUB-004-http_json]`

**Compatibility risk:** Low — enforces existing spec requirement.

---

### RC-12 — Mismatched contextId/taskId Not Rejected (P2)

**Specification:** A2A v1.0 §3.1.4 CORE-MULTI-006 — `SendMessage` with a `taskId` and a `contextId` that doesn't match the task's context MUST return an error. Forge doesn't validate this.

**Proposed fix:** In `RestHandler::buildRequest()` and `JsonRpcHandler::buildRequest()`, when both `taskId` and `contextId` are provided, look up the existing task and verify its `contextId` matches. If not, throw `A2aError::invalidParams()` or appropriate error.

**Affected files:**
- `packages/mezzio/src/Handler/RestHandler.php:250-275` — `buildRequest()`
- `packages/mezzio/src/Handler/JsonRpcHandler.php:295-320` — `buildRequest()`

**Regression tests:** `test_reject_mismatching_context[jsonrpc]`

**Compatibility risk:** Low — enforces existing spec requirement.

---

### RC-2 — Agent Card Caching Headers (P3)

**Specification:** A2A v1.0 §8.6.1 CARD-CACHE-001/002 — Agent Card responses SHOULD include `Cache-Control` with `max-age` and `ETag` headers. These are SHOULD-level (not MUST).

**Proposed fix:** Add `Cache-Control: max-age=<seconds>` and `ETag` headers to `AgentCardHandler::handle()` response.

**Affected files:**
- `packages/mezzio/src/Handler/AgentCardHandler.php:78-80` — response headers

**Regression tests:** `test_cache_control_present`, `test_cache_control_has_max_age`, `test_etag_present`

**Compatibility risk:** Low — additive headers only.

---

## 3. Remediation Dependencies and Ordering

| Order | Root Cause | Depends On | Status | Rationale |
|---|---|---|---|---|
| 1 | RC-1 (Content-Type) | — | **COMPLETED** Phase 25 | Affects all HTTP+JSON responses; foundational |
| 2 | RC-6 (Message vs Task) | — | **COMPLETED** Phase 25 | P0, breaks basic interoperability |
| 3 | RC-3 (Extra properties) | RC-1 | Open | Content-Type change may affect schema validation |
| 4 | RC-11 (Terminal task) | — | Open | Independent, P1 |
| 5 | RC-8 (Push notification) | — | Open | Independent, P1 |
| 6 | RC-4 (Missing artifacts) | — | Open | Independent, P2 |
| 7 | RC-7 (Unknown taskId) | RC-12 | Open | Both involve task ID validation |
| 8 | RC-12 (Mismatched contextId) | — | Open | Independent, P2 |
| 9 | RC-9 (Extended card) | — | Open | Independent, P2 |
| 10 | RC-10 (Subscribe task) | — | Open | Independent, P2 |
| 11 | RC-2 (Caching headers) | — | Open | P3, SHOULD-level, additive |
| — | RC-5 (Test harness only) | — | N/A | Not a production fix; optional test-fixture enhancement |

---

## 4. Regression Test Requirements

For each fix, the following regression tests should be added or verified:

| Root Cause | New Regression Tests | Existing TCK Tests | Status |
|---|---|---|---|
| RC-1 | Unit test for `A2aProtocol::MEDIA_TYPE` value | `test_response_content_type`, `test_error_content_type` | **COMPLETED** Phase 25 |
| RC-3 | Schema validation unit tests for Task serialization | `test_response_validates_against_schema` (x5) | Open |
| RC-6 | Unit test for `message:send` returning Message | `test_returns_message_with_text_part` (x2) | **COMPLETED** Phase 25 |
| RC-7 | Unit test for unknown taskId rejection | `test_must_requirement[CORE-MULTI-004-*]` (x2) | Open |
| RC-8 | Unit test for push notification error codes | `test_push_not_supported_*` (x4) | Open |
| RC-9 | Unit test for extended card error code | `test_extended_card_not_supported_jsonrpc` | Open |
| RC-10 | Unit test for subscribe task existence check | `test_must_requirement[STREAM-SUB-004-http_json]` | Open |
| RC-11 | Unit test for terminal task rejection | `test_send_message_to_terminal_task[jsonrpc]` | Open |
| RC-12 | Unit test for contextId/taskId mismatch | `test_reject_mismatching_context[jsonrpc]` | Open |
| RC-2 | Unit test for Agent Card caching headers | `test_cache_control_*` (x3) | Open |
| RC-5 | None (test harness only) | `test_task_has_*_artifact[jsonrpc]` (x4) | N/A |

---

## 5. Compatibility Risks and Public API Impact

| Root Cause | Public API Change? | Client Impact | Mitigation | Status |
|---|---|---|---|---|
| RC-1 | No (header value only) | HTTP+JSON clients may need to accept `application/json` | None needed | **COMPLETED** Phase 25 |
| RC-3 | No (response field set) | Clients depending on extra fields may break | Document field removal | Open |
| RC-6 | Yes (response shape) | `message:send` clients expecting Task will break | Breaking but spec-correct | **COMPLETED** Phase 25 |
| RC-7 | Yes (error behavior) | Clients relying on server-assigned IDs for unknown taskIds will break | Breaking but spec-correct | Open |
| RC-8 | No (error code only) | Push notification clients benefit from correct codes | None needed | Open |
| RC-9 | No (error code only) | Extended card clients benefit from correct codes | None needed | Open |
| RC-10 | No (error behavior) | SubscribeToTask clients benefit from correct 404 | None needed | Open |
| RC-11 | No (error behavior) | Terminal task clients benefit from error | None needed | Open |
| RC-12 | No (error behavior) | Context mismatch clients benefit from error | None needed | Open |
| RC-2 | No (header addition) | None | None needed | Open |
| RC-5 | N/A (test harness) | None | None needed | N/A |

---

## 6. Product-Level Interoperability Concerns (Outside TCK Coverage)

### Streaming semantics (high priority, not TCK-covered)

**Concern:** Agent text during streaming is delivered as `artifactUpdate` frames rather than conversational `message` frames.

**Required investigation:**
1. Inspect `ExecutionEvent` model (`packages/core/src/ExecutionEvent.php`)
2. Inspect `StreamFrameTranslator` (`packages/mezzio/src/Stream/StreamFrameTranslator.php`)
3. Verify against A2A v1.0 streaming semantics (§4.2)
4. Compare with official Python SDK
5. Decide representation of conversational messages, artifacts, status updates

**Not addressed by TCK remediation.** Must be tracked separately.

---

## 7. Validation Checklist

- [x] All 30 failed test IDs accounted for in this plan (26 production + 4 test-harness)
- [x] Run 1 and Run 2 failure identities verified identical
- [x] Every root cause supported by source or protocol evidence
- [x] No historical finding incorrectly presented as current defect
- [x] All skipped tests (137) remain separately documented
- [x] RC-5 classified as test-harness only (not production defect)
- [x] RC-1 resolved: `A2aProtocol::MEDIA_TYPE` → `application/json` (commit `95b362f`)
- [x] RC-6 resolved: `sendMessage()` returns Message on immediate completion (commit `c62793e`)
- [x] All mezzio tests pass (200 tests, 816 assertions)
- [x] All core tests pass (212 tests, 17224 assertions)
- [x] PHP syntax check passes on all changed files
- [ ] Product-level streaming concerns remain visible
- [ ] No production code modified in this phase
- [ ] No official TCK files modified

---

## 8. Estimated Effort

| Priority | Root Causes | Tests | Est. Effort | Status |
|---|---|---|---|---|
| P0 | 2 (RC-1, RC-6) — **COMPLETED** | 4 | 1-2 days → **done** | **COMPLETED** Phase 25 |
| P1 | 3 (RC-3, RC-8, RC-11) | 10 | 2-3 days | Open |
| P2 | 5 (RC-4, RC-7, RC-9, RC-10, RC-12) | 9 | 2-3 days | Open |
| P3 | 1 (RC-2) | 3 | 0.5 day | Open |
| — | 1 (RC-5, test harness) | 4 | N/A (test fixture) | N/A |

**Total:** 11 production root causes + 1 test-harness root cause, 26 production failures + 4 test-harness failures, 2 root causes resolved (RC-1, RC-6), 9 root causes remaining open.
