# A2A Forge — TCK Remediation Plan (Phase 24/25)

**Status:** Phase 26 reassessment — RC-1 verified; RC-6 PARTIAL (JSON-RPC resolved, HTTP+JSON envelope RC-13 remains); RC-11/RC-12 unverified (SKIPPED in fresh run); RC-13 added. Prioritized by confirmed MUST defects first. Investigative plan only; no production code modified in Phase 26.

**Starting commit:** `2fd3dcf` (Phase 25)
**Branch:** `work/a2a-v1-conformance`

**TCK:** `a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b` (v1.0.0)

**Source:** Fresh Phase 26 TCK runs (two runs per transport, reproducible) + `AUDIT-TCK-MUST-MATRIX.md` (115 MUST: 35 PASS / 19 FAIL / 38 SKIPPED / 7 MANUAL / 16 NOT TESTED). Phase 24 inventory (30 failures) is historical and superseded for current status.

---

## 1. Prioritized Root-Cause Backlog

| Priority | Root Cause | Affected Tests | Transport(s) | Tests Blocked | Spec | Status |
|---|---|---|---|---|---|---|
| Priority | Root Cause | Affected Requirements (fresh) | Transport(s) | Class | Status |
|---|---|---|---|---|---|
| **P0** | RC-13 / RC-6-remainder: HTTP+JSON `message:send`/`getTask` response envelope not wrapped (flat vs spec `{"task":…}`/`{"message":…}`) | CORE-SEND-001, CORE-EXECUTION-MODE-001/002, DM-MSG-002, DM-PART-001, DM-SERIAL-004, DM-STATUS-001, DM-TASK-001/002, HTTP_JSON-FMT-001 (10 MUST) | httpjson only | Forge defect (confirmed) | **NEW Phase 26** — top priority |
| **P1** | RC-7: Unknown `taskId` treated as new task instead of `TaskNotFoundError` | CORE-MULTI-004 | both | Forge defect (confirmed) | Open |
| **P1** | RC-8: Push-notification error mapping wrong (-32601/405 vs -32003/400) | CORE-CAP-001, JSONRPC-SSE-002, HTTP_JSON-STATUS-001 (3 MUST) | both | Forge defect (confirmed) | Open |
| **P1** | RC-9: Extended agent card returns -32007 instead of -32004 | CORE-CAP-003 (1 MUST) | jsonrpc only | Forge defect (confirmed) | Open |
| **P1** | RC-10: SubscribeToTask on nonexistent task returns 400 instead of 404 | STREAM-SUB-004 (1 MUST) | httpjson only | Forge defect (confirmed) | Open |
| **P2** | STREAM-ORDER-001: streaming event ordering / `statusUpdate` shape | STREAM-ORDER-001 (1 MUST) | both | Streaming investigation | Open (see ../streaming/AUDIT-STREAMING-SEMANTICS.md) |
| **Re-test** | RC-11: SendMessage to terminal task not rejected | CORE-SEND-002 (1 MUST) | jsonrpc | Unverified — SKIPPED (RC-6 Message blocks taskId extract) | Not exercised; needs harness/TCK adjustment to re-test |
| **Re-test** | RC-12: SendMessage with mismatching contextId/taskId not rejected | CORE-MULTI-006 (1 MUST) | jsonrpc | Unverified — SKIPPED (taskId extract) | Not exercised; needs re-test setup |
| **Superseded** | RC-3: Task extra properties | (httpjson failures now RC-13) | httpjson | Superseded by RC-13 envelope | Not independently confirmed in fresh run |
| **Superseded** | RC-4: HTTP+JSON artifacts omit `artifacts` | (DM-ART-001 httpjson now RC-13; jsonrpc is RC-5 harness) | both | Superseded by RC-13/RC-5 | Not independently confirmed |
| **Deferred (SHOULD)** | RC-2: Agent Card missing `Cache-Control`/`max-age`/`ETag` | CARD-CACHE-001/002 (SHOULD) | agent_card | SHOULD-level | Deferred per scope |
| **Resolved** | RC-1: HTTP+JSON Content-Type `application/a2a+json` → `application/json` | HTTP_JSON-SVC-001 | httpjson | Verified | RESOLVED Phase 25 (`95b362f`) |
| **Partial** | RC-6: `message:send` returns Task instead of Message | jsonrpc part resolved; httpjson part = RC-13 | jsonrpc (ok), httpjson (RC-13) | Partial | JSON-RPC RESOLVED (`c62793e`); httpjson = RC-13 |

**Totals (fresh MUST):** 19 failing requirements across 9 root causes (RC-13×10, RC-7×1, RC-8×3, RC-9×1, RC-10×1, STREAM-ORDER-001×1, DM-ART-001+DM-MSG-001 mixed×2). Plus 2 unverified (RC-11/RC-12, SKIPPED). Plus RC-2 SHOULD (deferred). RC-3/RC-4 superseded. RC-1 resolved; RC-6 partial.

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

### RC-6 — message:send Returns Task Instead of Message (P0) — PARTIAL (JSON-RPC resolved; HTTP+JSON envelope = RC-13)

**Specification:** A2A v1.0 §4.1.6 — `message:send` MUST return a `Message` object (not a `Task`) when the operation completes successfully. Forge returned `taskFromRecord()` / `taskFromExecutionResult()` which produce Task-shaped objects.

**Fix applied (Phase 25, commit `c62793e`) — JSON-RPC VERIFIED:** In `JsonRpcHandler::sendMessage()`, when the task completes without `returnImmediately`, returns `['result' => ['message' => ...]]` (a wrapped Message) instead of a Task. `CORE-SEND-001` jsonrpc PASS in the fresh Phase 26 run.

**HTTP+JSON NOT fixed — escalated to RC-13 (NEW):** `RestHandler::sendMessage()` still returns a FLAT Message (`taskFromExecutionResult` / `wireMessage` fields at top level) instead of the spec-required wrapped `{"message": {…}}`. `GET /a2a/tasks/{id}` likewise returns a flat Task instead of `{"task": {…}}`. This is the unifying root cause of the 10 HTTP+JSON MUST failures now classified as RC-13. The jsonrpc path is correct; the httpjson path needs the same wrapping.

**Affected files:**
- `packages/mezzio/src/Handler/JsonRpcHandler.php` — FIXED (wrapped `message`)
- `packages/mezzio/src/Handler/RestHandler.php` — `sendMessage()`/`getTask()` still flat; REOPENED under RC-13
- `packages/mezzio/src/Handler/RestHandler.php` — `getTask()` returns flat Task (RC-13)

**Regression tests:** `test_returns_message_with_text_part[jsonrpc]` PASS; `[http_json]` now covered by RC-13.

**Compatibility risk:** Medium — changes response shape for `message:send` (spec-correct). httpjson wrapping pending under RC-13.

**Verification:** JSON-RPC verified Phase 26 (CORE-SEND-001 jsonrpc PASS). HTTP+JSON envelope still failing (RC-13).

---

### RC-3 — Task Extra/Additional Properties (P1) — SUPERSEDED by RC-13 (Phase 26)

**Phase 26 status:** Not independently confirmed in the fresh run. The HTTP+JSON failures previously attributed to RC-3 (DM-TASK-001/002, HTTP_JSON-FMT-001, CORE-EXECUTION-MODE-001/002) are now unified under **RC-13** (flat-vs-wrapped response envelope): the TCK validates against the spec's wrapped `{"task":…}` shape, and Forge returns a flat object, so field-level "additional properties" checks fail as a consequence of the missing wrapper rather than excess fields. There is no separate evidence that Forge emits genuinely extra/undeclared properties once the envelope is correct.

**Action:** Do not remediate RC-3 independently. Re-assess after RC-13 is fixed; re-run TCK to confirm whether any residual schema issue remains.

---

### RC-11 — SendMessage to Terminal Task Not Rejected (P1) — UNVERIFIED / SKIPPED (Phase 26)

**Phase 26 status:** Not exercised in the fresh run. `CORE-SEND-002[jsonrpc]` is SKIPPED with `"Could not extract task ID from send_message response"`. Because RC-6 made `message:send` return a `Message` (spec-correct) on immediate completion, the test's follow-up that chains a send to a terminal task cannot resolve a taskId from that response. The defect (accepting a message on a terminal task) is therefore **not confirmed and not fixed** in Phase 26.

**Action:** Unverified open risk. To exercise it, adjust the test/harness so the terminal-task send establishes/uses a taskId independently of the immediate-completion `message:send` response (e.g., submit a long-running task first, then send to its terminal state), then re-run. Until re-tested, RC-11 must not be counted as fixed or as failing.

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

### RC-4 — HTTP+JSON Missing Artifacts (P2) — SUPERSEDED by RC-13 / RC-5 (Phase 26)

**Phase 26 status:** Not independently confirmed. The httpjson DM-ART-001 failure is now attributed to **RC-13** (flat envelope); the jsonrpc DM-ART-001 aspect is **RC-5** (test harness — synchronous executor returns a Message with no Task/artifacts for the artifact probe). There is no separate evidence that Forge omits an `artifacts` field beyond what the envelope/harness explain.

**Action:** Do not remediate RC-4 independently. Re-assess after RC-13 (httpjson) and RC-5/harness review (jsonrpc) are addressed.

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

### RC-12 — Mismatched contextId/taskId Not Rejected (P2) — UNVERIFIED / SKIPPED (Phase 26)

**Phase 26 status:** Not exercised in the fresh run. `CORE-MULTI-006[jsonrpc]` is SKIPPED with the same taskId-extraction error, so the mismatch validation defect is **not confirmed and not fixed** in Phase 26.

**Action:** Unverified open risk. Re-test with a setup that obtains a taskId independent of the immediate-completion `message:send` response (e.g., a long-running submission), then re-run. Until re-tested, RC-12 must not be counted as fixed or failing.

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
| 1 | RC-1 (Content-Type) | — | **COMPLETED** Phase 25 (`95b362f`) | Affects all HTTP+JSON responses; verified |
| 2 | RC-13 / RC-6-remainder (HTTP+JSON envelope) | RC-1 | **NEW Phase 26** — top priority | P0, 10 httpjson MUST failures |
| 3 | RC-7 (Unknown taskId) | RC-13 | Open | P1, CORE-MULTI-004 |
| 4 | RC-8 (Push notification) | — | Open | P1, 3 MUST |
| 5 | RC-9 (Extended card) | — | Open | P1, CORE-CAP-003 (jsonrpc) |
| 6 | RC-10 (Subscribe task) | — | Open | P1, STREAM-SUB-004 (httpjson) |
| 7 | STREAM-ORDER-001 (streaming) | — | Open (see ../streaming/AUDIT-STREAMING-SEMANTICS.md) | P2, both transports |
| 8 | RC-11 (Terminal task) | — | Unverified / SKIPPED — re-test setup needed | P1, not exercised |
| 9 | RC-12 (Mismatched contextId) | — | Unverified / SKIPPED — re-test setup needed | P2, not exercised |
| 10 | RC-3 (Extra properties) | RC-13 | Superseded — re-assess after RC-13 | No separate evidence |
| 11 | RC-4 (Missing artifacts) | RC-13 / RC-5 | Superseded — re-assess after RC-13/RC-5 | No separate evidence |
| 12 | RC-2 (Caching headers) | — | Open | SHOULD-level, deferred |
| — | RC-5 (Test harness only) | — | N/A | Not a production fix; optional test-fixture enhancement |

---

## 4. Regression Test Requirements

For each fix, the following regression tests should be added or verified:

| Root Cause | New Regression Tests | Existing TCK Tests | Status |
|---|---|---|---|
| RC-1 | Unit test for `A2aProtocol::MEDIA_TYPE` value | `test_response_content_type`, `test_error_content_type` | **COMPLETED** Phase 25 |
| RC-13 | HTTP+JSON envelope unit test (`message`/`task` wrapper) | `test_returns_message_with_text_part[http_json]` (after fix), `test_get_task[*-http_json]` | **NEW Phase 26** — add wrapper assertions |
| RC-7 | Unit test for unknown taskId rejection | `test_must_requirement[CORE-MULTI-004-*]` (x2) | Open |
| RC-8 | Unit test for push notification error codes | `test_push_not_supported_*` (x4) | Open |
| RC-9 | Unit test for extended card error code | `test_extended_card_not_supported_jsonrpc` | Open |
| RC-10 | Unit test for subscribe task existence check | `test_must_requirement[STREAM-SUB-004-http_json]` | Open |
| STREAM-ORDER-001 | Streaming event ordering/`statusUpdate` unit tests | `test_stream_order_*` (see ../streaming/AUDIT-STREAMING-SEMANTICS.md) | Open |
| RC-11 | Unit test for terminal task rejection | `test_send_message_to_terminal_task[jsonrpc]` — needs re-test setup (taskId independent of immediate-completion Message) | Unverified / SKIPPED |
| RC-12 | Unit test for contextId/taskId mismatch | `test_reject_mismatching_context[jsonrpc]` — needs re-test setup | Unverified / SKIPPED |
| RC-2 | Unit test for Agent Card caching headers | `test_cache_control_*` (x3) | Open (SHOULD) |
| RC-5 | None (test harness only) | `test_task_has_*_artifact[jsonrpc]` (x4) | N/A |

---

## 5. Compatibility Risks and Public API Impact

| Root Cause | Public API Change? | Client Impact | Mitigation | Status |
|---|---|---|---|---|
| RC-1 | No (header value only) | HTTP+JSON clients may need to accept `application/json` | None needed | **COMPLETED** Phase 25 |
| RC-13 | Yes (response shape) | HTTP+JSON clients expecting flat `message`/`task` will break; wrapped shape is spec-correct | Breaking but spec-correct | **NEW Phase 26** |
| RC-7 | Yes (error behavior) | Clients relying on server-assigned IDs for unknown taskIds will break | Breaking but spec-correct | Open |
| RC-8 | No (error code only) | Push notification clients benefit from correct codes | None needed | Open |
| RC-9 | No (error code only) | Extended card clients benefit from correct codes | None needed | Open |
| RC-10 | No (error behavior) | SubscribeToTask clients benefit from correct 404 | None needed | Open |
| STREAM-ORDER-001 | Yes (event shape/order) | Streaming clients may need to handle reordered/`statusUpdate` events | Breaking but spec-correct | Open |
| RC-11 | No (error behavior) | Terminal task clients benefit from error | None needed | Unverified / re-test |
| RC-12 | No (error behavior) | Context mismatch clients benefit from error | None needed | Unverified / re-test |
| RC-2 | No (header addition) | None | None needed | Open (SHOULD) |
| RC-3 | Superseded by RC-13 — re-assess | — | — | No separate fix |
| RC-4 | Superseded by RC-13/RC-5 — re-assess | — | — | No separate fix |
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
- [x] RC-1 verified: `A2aProtocol::MEDIA_TYPE` → `application/json` (commit `95b362f`)
- [~] RC-6 partial: JSON-RPC `sendMessage()` returns Message (`c62793e`); HTTP+JSON envelope still flat → RC-13
- [ ] RC-13 pending: wrap httpjson `message:send`/`getTask` in `{"message":…}`/`{"task":…}`
- [ ] All mezzio tests pass (200 tests, 816 assertions)
- [ ] All core tests pass (212 tests, 17224 assertions)
- [ ] PHP syntax check passes on all changed files
- [ ] Product-level streaming concerns remain visible
- [ ] No production code modified in Phase 26 (investigative)
- [ ] No official TCK files modified

---

## 8. Estimated Effort

| Priority | Root Causes | Tests | Est. Effort | Status |
|---|---|---|---|---|
| P0 | 1 (RC-13 / RC-6-remainder HTTP+JSON envelope) | 10 | 1-2 days | **NEW Phase 26** — top priority |
| P1 | 4 (RC-7, RC-8, RC-9, RC-10) | 6 | 2-3 days | Open |
| P1 | 1 (STREAM-ORDER-001) | 1 | Investigation + fix, 1-2 days | Open (../streaming/AUDIT-STREAMING-SEMANTICS.md) |
| Re-test | 2 (RC-11, RC-12) | 2 | Re-test setup, small | Unverified / SKIPPED |
| Deferred | 1 (RC-2, SHOULD) | 2 (SHOULD) | 0.5 day | Deferred |
| Superseded | 2 (RC-3, RC-4) | absorbed by RC-13/RC-5 | Re-assess after RC-13 | No separate fix |
| Resolved | 1 (RC-1) | 1 | done | **COMPLETED** Phase 25 (`95b362f`) |
| Partial | 1 (RC-6 jsonrpc) | jsonrpc done | done | **PARTIAL** (`c62793e`); httpjson = RC-13 |

**Total (fresh MUST):** 9 root causes with confirmed defects (RC-13, RC-7, RC-8, RC-9, RC-10, STREAM-ORDER-001, DM-ART-001+DM-MSG-001 mixed) covering 19 failing MUST requirements. Plus 2 unverified (RC-11/RC-12, SKIPPED), 1 SHOULD deferred (RC-2), 2 superseded (RC-3/RC-4), RC-1 resolved, RC-6 partial.
