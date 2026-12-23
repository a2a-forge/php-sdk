# A2A Forge — MUST Requirement Conformance Matrix

**Phase 26 — Fresh A2A v1.0 TCK Baseline and MUST Conformance Audit**
**Branch:** `work/a2a-v1-conformance` (from `origin/main` @ `2fd3dcf`)
**Status:** Authoritative MUST conformance source for Phase 26. Investigative only — no production code modified.
**Date:** 2026-12-21

---

## 1. Scope and method

This matrix covers every MUST-level requirement in the pinned official A2A v1.0 TCK
(`a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b`) that maps to a
tracked `RequirementSpec` in the TCK registry (`tck/requirements/registry.py`, 133 requirements
total; 115 are MUST).

Results are derived from **fresh, reproducible TCK runs** against the Phase 25 implementation
(`origin/main` @ `2fd3dcf`), NOT from stale `compatibility.json` or historical audits. Each
requirement's status is read from the TCK's own collector output (`compatibility.json`) and
cross-checked against the JUnit XML (`junitreport.xml`) and raw pytest logs.

Two transports are measured independently:

- **JSON-RPC** — run with `--transport jsonrpc`
- **HTTP+JSON** — run with `--transport http_json`

grpc is out of scope (filtered by `--transport`).

Run-level results (full suite, all requirement levels, 263 tests collected each):

| Transport | Run 1 | Run 2 | Reproducible |
|---|---|---|---|
| JSON-RPC | 57 passed / 13 failed / 193 skipped | 57 / 13 / 193 | Yes (identical FAIL sets) |
| HTTP+JSON | 48 passed / 18 failed / 197 skipped | 48 / 18 / 197 | Yes (identical FAIL sets) |

## 1.1 Post-fix independent re-verification (Phase 26 branch `work/a2a-v1-conformance`)

The Phase 26 production fixes (`b4e81e7`) were independently re-verified against the fixed branch
by re-running the pinned official TCK (`a2aproject/a2a-tck`, commit `5e6f37c`) against the live
Forge SUT (`http://127.0.0.1:8098`, researcher agent). Full suite results:

| Transport | Media type spec | Passed | Failed | Skipped | Evidence |
|---|---|---:|---:|---:|---|
| JSON-RPC | 1.0.1 (default) | 62 | 8 | 193 | `evidence/phase27/jsonrpc_full_postfix.log` |
| HTTP+JSON | 1.0.0 | 58 | 8 | 197 | `evidence/phase27/httpjson_full_postfix_1.0.0.log` |
| HTTP+JSON | 1.0.1 (TCK default) | 56 | 10 | 197 | `evidence/phase27/httpjson_full_postfix_1.0.1.log` |

Notes:
- The HTTP+JSON `@1.0.1` run adds 2 failures vs. `@1.0.0`: HTTP_JSON-SVC-001 (Content-Type
  `application/json` instead of `application/a2a+json` required by spec 1.0.1). SVC-001 is a SHOULD
  requirement, passes under spec 1.0.0, and was already failing pre-fix — it is a pre-existing
  media-version gap, not introduced by the Phase 26 fixes, and not part of the 19-requirement MUST set.
- All remaining MUST failures on both transports are classified by root cause in §2.1:
  Forge defects (RC-7, RC-8, RC-9, RC-10, RC-13), a streaming investigation item
  (STREAM-ORDER-001), and mixed-classification items (DM-ART-001, DM-MSG-001).
  SHOULD-level items (CARD-CACHE RC-2 deferred; SVC-001 pre-existing under 1.0.1)
  are not part of the 19-requirement MUST set. Zero remaining MUST failures are
  unclassified; none are implied to be fixed.

MUST-level runs (`--level must`, 229 selected each):

| Transport | Run 1 | Run 2 |
|---|---|---|
| JSON-RPC | 10 failed / 53 passed / 166 skipped / 34 deselected | identical |
| HTTP+JSON | 15 failed / 43 passed / 171 skipped / 34 deselected | identical |

Per-transport MUST requirement counts (from the full runs):

| Transport | MUST FAIL | total tests on transport |
|---|---:|---:|
| JSON-RPC | 7 requirements | 81 |
| HTTP+JSON | 17 requirements | 82 |

**19 distinct requirements fail on at least one transport** (union). 17 fail on HTTP+JSON,
7 fail on JSON-RPC; 5 fail on both.

### Status definitions (per the phase specification)

| Status | Meaning |
|---|---|
| `PASS` | Requirement verified successfully by the TCK on the reported transport(s). |
| `FAIL` | Requirement was tested and did not conform. |
| `SKIPPED` | An automated test was skipped (transport filter, capability gate, or fixture precondition). **Never a pass.** |
| `MANUAL` | Verification requires manual assessment (TLS, signing, client-side behavior). |
| `NOT TESTED` | No sufficient automated verification exists (0 TCK tests for the requirement). |
| `NOT APPLICABLE` | The requirement does not apply under the documented protocol conditions (e.g. push notifications disabled). |

For conditional requirements, the condition and why it applies/does not apply to Forge is
noted. An unsupported optional capability is **not** treated as an unconditional failure.

### Legend for the transport columns

- `R1/R2` = Run 1 / Run 2 result for that transport. The two runs are identical for every
  requirement (verified: identical pytest counts and identical requirement FAIL sets).
- `?` = **no automated TCK test recorded for that requirement on that transport in that run**
  (not applicable, not covered, or not collected). `?` is never a pass.
- `Final` = FAIL if the requirement fails on **either** transport; otherwise the aggregate
  status. `Final` never promotes SKIPPED/MANUAL/NOT TESTED to PASS.

---

## 2. Summary — 115 MUST requirements

| Final status | Count |
|---|---:|
| PASS | 35 |
| FAIL | 19 |
| SKIPPED | 38 |
| MANUAL | 7 |
| NOT TESTED | 16 |
| **Total** | **115** |

Transport-specific failures: HTTP+JSON 17, JSON-RPC 7 (union 19).

### 2.1 FAILING requirements by root cause (19)

| Root cause | Requirements | Transports | Class |
|---|---|---|---|
| RC-13 — HTTP+JSON response envelope not wrapped (`{"task":…}`/`{"message":…}` expected; Forge returns flat) | CORE-EXECUTION-MODE-001, CORE-EXECUTION-MODE-002, CORE-SEND-001, DM-MSG-002, DM-PART-001, DM-SERIAL-004, DM-STATUS-001, DM-TASK-001, DM-TASK-002, HTTP_JSON-FMT-001 | httpjson only | Forge defect (NEW Phase 26) |
| RC-7 — unknown `taskId` treated as new task instead of `TaskNotFoundError` | CORE-MULTI-004 | both | Forge defect |
| RC-8 — push-notification error mapping wrong (-32601/405 vs -32003/400) | CORE-CAP-001 (both), JSONRPC-SSE-002 (jsonrpc), HTTP_JSON-STATUS-001 (httpjson) | both | Forge defect |
| RC-9 — extended agent card returns -32007 instead of -32004 | CORE-CAP-003 | jsonrpc only | Forge defect |
| RC-10 — SubscribeToTask on nonexistent task returns 400 instead of 404 | STREAM-SUB-004 | httpjson only | Forge defect |
| STREAM-ORDER-001 — streaming event ordering/`statusUpdate` shape | STREAM-ORDER-001 | both | Streaming investigation (see §6) |
| RC-5 (test harness) + RC-13 (httpjson envelope) — mixed | DM-ART-001 (jsonrpc harness: immediate executor returns Message, no Task/artifacts; httpjson envelope) | both | Mixed |
| RC-5 (test harness text echo) + RC-13 (httpjson envelope) — mixed | DM-MSG-001 (jsonrpc: text `research: TCK artifact test` vs expected `Direct message response`; httpjson envelope) | both | Mixed |

### 2.2 The headline Phase 26 finding — RC-13 (HTTP+JSON envelope)

The A2A v1.0 HTTP+JSON binding requires the `message:send` and `getTask` responses to be
**wrapped** in a `task`/`message` object, but Forge's REST handlers return them **flat**:

- Spec `SendMessageResponse` is a oneof of `task`/`message` (spec §4.1.6, line 855–856;
  JSON-RPC form at line 2307 shows `{"result":{"task":…}|{"message":…}}`).
- Spec HTTP `message:send` response example (§6.6, line ~1661) shows `{"task": {…}}`.
- Spec HTTP `getTask` response example (§3.6.1 area, line ~2839) shows `{"task": {…}}`.
- TCK HTTP+JSON validators extract via `result.get("message")` / `result.get("task")…`
  (`tck/validators/http_json/payload.py`), i.e. they expect the wrapper.

Live evidence against the Phase 25 build (`127.0.0.1:8098`):

- `POST /a2a/message:send` → returns a **flat** Message
  (`{messageId, contextId, role, parts, taskId}`), not `{"message": {…}}`.
- `GET /a2a/tasks/{id}` → returns a **flat** Task
  (`{id, contextId, status, artifacts}`), not `{"task": {…}}`.

By contrast, JSON-RPC correctly returns `{"result":{"message":{…}}}` and passes the
corresponding requirements — which is why RC-13 is httpjson-only. **RC-6 (Task→Message on
immediate completion) is verified for JSON-RPC but NOT for HTTP+JSON**: the httpjson envelope
is still flat, producing 10 MUST failures. This corrects the Phase 25 claim that RC-6 was
fully resolved.

Note: the TCK HTTP+JSON *client* task-field helper (`_extract_http_json_task_field`) tolerates
flat bodies (`raw.get("task", raw)`), and the TCK `getTask`-after-send test skips because it
cannot extract a taskId from the flat/wrapped mismatch — so the getTask half of the envelope
defect is currently unverified (CORE-GET-001 SKIPPED) but is spec-nonconforming and should be
addressed with the message:send envelope fix.

| Requirement ID | Spec § | Title | HTTP+JSON R1/R2 | JSON-RPC R1/R2 | Tests | Defect | Final | Notes |
|---|---|---|---|---|---|---|---|---|
| `CORE-CAP-001` | 3.3.4 | Push notification operations return error when not supported | FAIL/FAIL | FAIL/FAIL | 2 | RC-8 | FAIL |  — AIP-193 status does not match PushNotificationNotSupportedError |
| `CORE-CAP-003` | 3.3.4 | Extended agent card operations return error when not supported | ?/? | FAIL/FAIL | 1 | RC-9 | FAIL |  |
| `CORE-EXECUTION-MODE-001` | 3.2.2 | Blocking mode waits for terminal or interrupted state | FAIL/FAIL | PASS/PASS | 3 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `CORE-EXECUTION-MODE-002` | 3.2.2 | Non-blocking mode returns immediately | FAIL/FAIL | PASS/PASS | 3 | RC-13 | FAIL |  — $: Additional properties are not allowed ('artifacts', 'contextId |
| `CORE-MULTI-004` | 3.4.2 | Agent returns TaskNotFoundError for invalid taskId in message | FAIL/FAIL | FAIL/FAIL | 3 | RC-7 | FAIL |  — Expected TaskNotFoundError but operation succeeded |
| `CORE-SEND-001` | 3.1.1 | SendMessage returns Task or Message | FAIL/FAIL | PASS/PASS | 3 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `DM-ART-001` | 4.1.7 | Artifact contains required fields | FAIL/FAIL | FAIL/FAIL | 13 | RC-5+RC-13 | FAIL |  — Response contains no artifacts |
| `DM-MSG-001` | 4.1.4 | Message contains required fields | FAIL/FAIL | FAIL/FAIL | 4 | RC-5+RC-13 | FAIL |  — Expected a Message response, but got a Task or no payload |
| `DM-MSG-002` | 4.1.5 | Role uses valid enumeration values | FAIL/FAIL | PASS/PASS | 1 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `DM-PART-001` | 4.1.6 | Part uses oneof semantics | FAIL/FAIL | PASS/PASS | 1 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `DM-SERIAL-004` | 5.7 | Required fields must be present in messages | FAIL/FAIL | PASS/PASS | 1 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `DM-STATUS-001` | 4.1.2 | TaskStatus contains required state field | FAIL/FAIL | PASS/PASS | 1 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `DM-TASK-001` | 4.1.1 | Task object contains required fields | FAIL/FAIL | PASS/PASS | 1 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `DM-TASK-002` | 4.1.3 | TaskState uses valid enumeration values | FAIL/FAIL | PASS/PASS | 1 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `HTTP_JSON-FMT-001` | 11.4 | Request and response JSON follows the protobuf schema | FAIL/FAIL | ?/? | 1 | RC-13 | FAIL |  — $: Additional properties are not allowed ('contextId', 'messageId |
| `HTTP_JSON-STATUS-001` | 5.4 | A2A errors map to correct HTTP status codes | FAIL/FAIL | ?/? | 7 | RC-8 | FAIL |  — AIP-193 status does not match PushNotificationNotSupportedError |
| `JSONRPC-SSE-002` | 5.4 | A2A error types mapped to correct JSON-RPC error codes | ?/? | FAIL/FAIL | 10 | RC-8 | FAIL |  |
| `STREAM-ORDER-001` | 3.5.2 | Events delivered in generation order | FAIL/FAIL | FAIL/FAIL | 3 | STREAMING | FAIL |  — Event 1: $.statusUpdate: 'final' does not match any of the regexe |
| `STREAM-SUB-004` | 3.1.6 | SubscribeToTask returns TaskNotFoundError for invalid task | FAIL/FAIL | PASS/PASS | 5 | RC-10 | FAIL |  — Status code mismatch: expected TaskNotFoundError (404), got 400 ( |
| `BIND-FIELD-001` | 5.2 | Agents must declare all supported protocols in AgentCard | ?/? | ?/? | 1 | - | SKIPPED |  |
| `CARD-DISC-001` | 8.1 | Agent Card must be available | ?/? | ?/? | 1 | - | SKIPPED |  |
| `CARD-EXT-001` | 3.1.11 | Extended Agent Card requires authentication | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `CARD-EXT-002` | 3.1.11 | Extended card not configured returns specific error | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `CARD-PROTO-001` | 8.3 | AgentCard must properly declare supported protocols | ?/? | ?/? | 1 | - | SKIPPED |  |
| `CARD-PROTO-002` | 8.3.1 | Each interface must declare transport and URL | ?/? | ?/? | 1 | - | SKIPPED |  |
| `CARD-STRUCT-001` | 4.4.1 | AgentCard contains required fields | ?/? | ?/? | 2 | - | SKIPPED |  |
| `CORE-CANCEL-001` | 3.1.5 | CancelTask returns updated task with cancellation status | ?/? | ?/? | 2 | - | SKIPPED | SKIPPED (taskId extract); unverified |
| `CORE-CANCEL-002` | 3.1.5 | CancelTask returns TaskNotCancelableError for terminal tasks | ?/? | ?/? | 2 | - | SKIPPED | SKIPPED (capability/fixture); unverified |
| `CORE-CAP-002` | 3.3.4 | Streaming operations return error when not supported | ?/? | SKIPPED/SKIPPED | 1 | - | SKIPPED | SKIPPED capability-gated (pushNotifications=false); N/A unless push enabled |
| `CORE-CAP-004` | 3.3.4 | Required extension missing returns ExtensionSupportRequiredErr | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 2 | - | SKIPPED | SKIPPED capability-gated; N/A |
| `CORE-GET-001` | 3.1.3 | GetTask returns current task state | ?/? | ?/? | 2 | - | SKIPPED | SKIPPED (taskId extract); Forge getTask flat (spec-wrapped expected) - envelope unverified |
| `CORE-HIST-002` | 3.2.4 | History length does not exceed requested historyLength | ?/? | ?/? | 2 | - | SKIPPED |  |
| `CORE-MULTI-005` | 3.4.3 | Agent infers contextId from task when only taskId provided | ?/? | ?/? | 2 | - | SKIPPED | SKIPPED (taskId extract); unverified |
| `CORE-MULTI-006` | 3.4.3 | Agent rejects mismatching contextId and taskId | ?/? | ?/? | 2 | - | SKIPPED | SKIPPED (taskId extract); RC-12 unverified, not fixed |
| `CORE-SEND-002` | 3.1.1 | SendMessage rejects messages to terminal tasks | ?/? | ?/? | 2 | - | SKIPPED | SKIPPED (RC-6 Message blocks taskId extract); RC-11 unverified, not fixed |
| `GRPC-ERR-001` | 10.6 | A2A errors include ErrorInfo in status details | ?/? | ?/? | 2 | - | SKIPPED |  |
| `GRPC-ERR-002` | 5.4 | A2A error types mapped to correct gRPC status codes | ?/? | ?/? | 5 | - | SKIPPED |  |
| `GRPC-ERR-003` | 10.7 | gRPC streaming uses server streaming RPCs | ?/? | ?/? | 4 | - | SKIPPED |  |
| `GRPC-META-001` | 10.2 | Service parameters transmitted as gRPC metadata | ?/? | ?/? | 1 | - | SKIPPED |  |
| `GRPC-SVC-001` | 10.1 | Implement A2AService gRPC service | ?/? | ?/? | 1 | - | SKIPPED |  |
| `GRPC-SVC-002` | 10.1 | Use Protocol Buffers version 3 serialization | ?/? | ?/? | 1 | - | SKIPPED |  |
| `PUSH-CREATE-001` | 3.1.7 | CreatePushNotificationConfig establishes webhook endpoint | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-CREATE-002` | 3.1.7 | Push config persists until task completion or deletion | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-DEL-001` | 3.1.10 | DeletePushNotificationConfig permanently removes config | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-DEL-002` | 3.1.10 | DeletePushNotificationConfig is idempotent | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-DELIVER-001` | 4.3.3 | Agent includes authentication in webhook requests | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-DELIVER-002` | 4.3.3 | Agent attempts delivery at least once per webhook | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-DELIVER-003` | 4.3.3 | Webhook payload uses StreamResponse format | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-GET-001` | 3.1.8 | GetPushNotificationConfig returns configuration details | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-GET-002` | 3.1.8 | GetPushNotificationConfig fails for nonexistent config | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `PUSH-LIST-001` | 3.1.9 | ListPushNotificationConfigs returns all active configs | SKIPPED/SKIPPED | SKIPPED/SKIPPED | 3 | - | SKIPPED |  |
| `STREAM-ORDER-002` | 3.5.2 | Events broadcast to all active streams | ?/? | ?/? | 2 | - | SKIPPED |  |
| `STREAM-ORDER-003` | 3.5.2 | Each stream receives same events in same order | ?/? | ?/? | 2 | - | SKIPPED |  |
| `STREAM-ORDER-004` | 3.5.2 | Closing one stream does not affect others | ?/? | ?/? | 2 | - | SKIPPED |  |
| `STREAM-SUB-001` | 3.1.6 | SubscribeToTask returns Task as first event | ?/? | ?/? | 2 | - | SKIPPED |  |
| `STREAM-SUB-002` | 3.1.6 | SubscribeToTask stream terminates at terminal state | ?/? | ?/? | 2 | - | SKIPPED |  |
| `STREAM-SUB-003` | 3.1.6 | SubscribeToTask rejects terminal tasks | ?/? | ?/? | 2 | - | SKIPPED |  |
| `AUTH-TLS-001` | 7.1 | Production deployments must use encrypted communication | ?/? | ?/? | 0 | - | MANUAL |  |
| `BIND-CUSTOM-002` | 5.8 | Breaking custom binding changes use a new URI | ?/? | ?/? | 0 | - | MANUAL |  |
| `CARD-CLIENT-001` | 8.3.2 | Clients use the selected interface tenant in every request | ?/? | ?/? | 0 | - | MANUAL |  |
| `CARD-SIGN-001` | 8.4.1 | Agent Card canonicalized with JCS before signing | ?/? | ?/? | 0 | - | MANUAL |  |
| `CARD-SIGN-002` | 8.4.1 | Signatures field excluded from signed content | ?/? | ?/? | 0 | - | MANUAL |  |
| `CARD-SIGN-003` | 8.4.2 | Signature protected header includes required parameters | ?/? | ?/? | 0 | - | MANUAL |  |
| `CARD-SIGN-004` | 8.4.3 | Expired or revoked keys must not be used for verification | ?/? | ?/? | 0 | - | MANUAL |  |
| `AUTH-INTASK-001` | 7.6.1 | Agent MUST use a Task to track operation requiring authorizati | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `AUTH-INTASK-002` | 7.6.1 | Agent MUST transition to auth_required state | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `AUTH-INTASK-003` | 7.6.1 | Agent MUST include status message explaining authorization | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `AUTH-INTASK-004` | 7.6.1 | Agent MUST arrange to receive credentials out-of-band | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `AUTH-SCOPE-001` | 13.1 | Authorization checks on every operation request | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `AUTH-SCOPE-002` | 13.1 | Results scoped to caller's authorization boundaries | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `AUTH-SCOPE-003` | 3.3.2 | Server must not reveal existence of unauthorized resources | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `AUTH-SERVER-002` | 7.4 | Server must authenticate every incoming request | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `BIND-EQUIV-001` | 5.1 | All supported protocols provide identical functionality | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `BIND-EQUIV-002` | 5.1 | All bindings return semantically equivalent results | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `BIND-EQUIV-003` | 5.1 | All bindings map errors consistently | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `BIND-EQUIV-004` | 5.1 | All bindings support same authentication schemes | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `GRPC-SVC-003` | 10.1 | gRPC over HTTP/2 with TLS | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `VER-CLIENT-001` | 3.6.1 | Clients must send A2A-Version header with each request | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `VER-CLIENT-002` | 3.6 | Patch version numbers must not affect negotiation | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `VER-SERVER-001` | 3.6.2 | Agent processes requests using requested version semantics | ?/? | ?/? | 0 | - | NOT TESTED |  |
| `CORE-CANCEL-003` | 3.1.5 | CancelTask returns TaskNotFoundError for invalid task ID | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-ERR-001` | 3.3.2 | Server returns appropriate errors with actionable information | PASS/PASS | PASS/PASS | 2 | - | PASS |  |
| `CORE-ERR-002` | 3.3.2 | Server validates all input parameters before processing | PASS/PASS | PASS/PASS | 2 | - | PASS |  |
| `CORE-GET-002` | 3.1.3 | GetTask returns TaskNotFoundError for invalid task ID | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-LIST-001` | 3.1.4 | ListTasks returns only authorized tasks | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-LIST-002` | 3.1.4 | ListTasks uses cursor-based pagination | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-LIST-003` | 3.1.4 | ListTasks sorts by status timestamp descending | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-LIST-004` | 3.1.4 | ListTasks nextPageToken empty string on final page | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-LIST-005` | 3.1.4 | ListTasks omits artifacts when includeArtifacts is false | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-MULTI-001a` | 3.4.1 | Generated contextId must be included in response | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-MULTI-002a` | 3.4.1 | Agent rejects unacceptable client-provided contextId | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-MULTI-003` | 3.4.2 | Agent generates unique taskId for new tasks | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-SEND-003` | 3.1.1 | SendMessage returns ContentTypeNotSupportedError for unsupport | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-STREAM-001` | 3.1.2 | SendStreamingMessage establishes streaming connection | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-STREAM-002` | 3.1.2 | Message-only stream contains exactly one Message then closes | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `CORE-STREAM-003` | 3.1.2 | Task lifecycle stream begins with Task and closes at terminal  | PASS/PASS | PASS/PASS | 3 | - | PASS |  |
| `DM-SERIAL-001` | 5.5 | JSON serialization uses camelCase field names | PASS/PASS | PASS/PASS | 1 | - | PASS |  |
| `DM-SERIAL-002` | 5.5 | Enum values use ProtoJSON string representation | PASS/PASS | PASS/PASS | 1 | - | PASS |  |
| `DM-SERIAL-003` | 5.6.1 | Timestamps use ISO 8601 format in UTC | PASS/PASS | PASS/PASS | 1 | - | PASS |  |
| `HTTP_JSON-ERR-001` | 11.6 | Error responses use google.rpc.Status JSON representation | PASS/PASS | ?/? | 3 | - | PASS |  |
| `HTTP_JSON-ERR-002` | 11.6 | A2A errors include ErrorInfo in details array | PASS/PASS | ?/? | 4 | - | PASS |  |
| `HTTP_JSON-QP-001` | 11.5 | Query parameter names use camelCase | PASS/PASS | ?/? | 1 | - | PASS |  |
| `HTTP_JSON-SSE-001` | 11.7 | REST streaming uses Server-Sent Events | PASS/PASS | ?/? | 1 | - | PASS |  |
| `HTTP_JSON-SVC-002` | 11.2 | Service parameters transmitted as HTTP headers | PASS/PASS | ?/? | 1 | - | PASS |  |
| `HTTP_JSON-URL-001` | 11.3 | RESTful resource-based URL patterns | PASS/PASS | ?/? | 1 | - | PASS |  |
| `HTTP_JSON-URL-002` | 11.3 | Standard HTTP methods for each operation | PASS/PASS | ?/? | 1 | - | PASS |  |
| `JSONRPC-ERR-001` | 9.5 | Error responses use JSON-RPC 2.0 error object structure | ?/? | PASS/PASS | 2 | - | PASS |  |
| `JSONRPC-ERR-002` | 9.5 | A2A-specific errors use codes -32001 to -32099 | ?/? | PASS/PASS | 1 | - | PASS |  |
| `JSONRPC-FMT-001` | 9.1 | Requests use JSON-RPC 2.0 format | ?/? | PASS/PASS | 0 | - | PASS |  |
| `JSONRPC-FMT-002` | 9.1 | Content-Type is application/json | ?/? | PASS/PASS | 0 | - | PASS |  |
| `JSONRPC-SSE-001` | 9.4.2 | Streaming uses Server-Sent Events with text/event-stream | ?/? | PASS/PASS | 3 | - | PASS |  |
| `JSONRPC-SVC-001` | 9.1 | Method names use PascalCase matching gRPC conventions | ?/? | PASS/PASS | 1 | - | PASS |  |
| `JSONRPC-SVC-002` | 9.2 | Service parameters transmitted as HTTP headers | ?/? | PASS/PASS | 1 | - | PASS |  |
| `VER-SERVER-002` | 3.6.2 | Agent returns VersionNotSupportedError for unsupported version | PASS/PASS | PASS/PASS | 2 | - | PASS |  |
| `VER-SERVER-003` | 3.6.2 | Agent interprets empty version header as 0.3 | ?/? | PASS/PASS | 1 | - | PASS |  |

---

## 3. Coverage completeness

### 3.1 MUST requirements covered by the TCK

115 MUST requirements have a TCK `RequirementSpec`. Of these:

- **93** have at least one automated TCK test on at least one transport (have test_ids).
- **22** have zero TCK tests (`NOT TESTED`, client-side/versioning/auth-scope checks the
  server TCK does not exercise).

### 3.2 MUST requirements NOT covered by the TCK (NOT TESTED — 16)

No automated TCK coverage exists; these are NOT passes. Examples: `VER-CLIENT-001/002`,
`VER-SERVER-001` (client-side version sending / patch semantics), `AUTH-INTASK-001..004`,
`AUTH-SCOPE-001..003`, `AUTH-SERVER-002`, `BIND-EQUIV-001..004`, `GRPC-SVC-003`,
`VER-CLIENT-002`, JSON-RPC formatting requirements with no collector entry
(`JSONRPC-FMT-001/002`). These require either manual verification or a harness/TCK extension
outside this phase's scope.

### 3.3 MUST requirements SKIPPED — with reason (38)

| Reason | Requirements |
|---|---|
| Capability-gated (agent declares `pushNotifications:false`, `extendedAgentCard:false`) | PUSH-CREATE-001/002, PUSH-GET-001/002, PUSH-LIST-001, PUSH-DEL-001/002, PUSH-DELIVER-001/002/003, CARD-EXT-001/002, CORE-CAP-002/004 |
| Transport filter (grpc/http_json not the run transport) | various GRPC-*, JSONRPC-*, HTTP_JSON-* rows where the other transport was filtered |
| **Fixture precondition — send_message returns Message (RC-6) so no taskId to extract** | CORE-SEND-002 (RC-11 unverified), CORE-MULTI-006 (RC-12 unverified), CORE-GET-001, CORE-CANCEL-001, CORE-MULTI-005 |

**Critical:** the last group are MUST requirements that Phase 24 had recorded as failures
(RC-11 send-to-terminal, RC-12 mismatched context). In the fresh run they are **SKIPPED, not
PASS** — the RC-6 Message response prevents the TCK from extracting a taskId to chain the
follow-up operation. Their defect status is therefore **UNVERIFIED in the fresh run**, not
fixed and not confirmed-failing. They must not be counted as passing.

### 3.4 MUST requirements requiring MANUAL verification (7)

`AUTH-TLS-001` (encrypted transport), `CARD-SIGN-001..004` (agent card signing), and
`CARD-CLIENT-001` (client tenant selection) — these are manual/infrastructure checks the
automated TCK does not execute for this harness.

### 3.5 Transport-limited skips

grpc-only requirements are SKIPPED because `--transport jsonrpc/http_json` filters grpc.
JSON-RPC-only and HTTP+JSON-only requirements show `?` on the non-run transport.

---

## 4. RC-1 and RC-6 verification (Phase 25)

### 4.1 RC-1 — HTTP+JSON Content-Type — VERIFIED

`application/json` is now used for all HTTP+JSON responses (success and error). Live checks:
`GET /a2a/tasks/{id}` → `application/json`; `POST /a2a/message:send` → `application/json`;
missing-task error → `application/json`. TCK `HTTP_JSON-SVC-001` (SHOULD, content-type) is
**PASS**. JSON-RPC (`application/json`) and Agent Card behavior unchanged. The
`--media-type-spec-version 1.0.0` runs confirm this. (Note: the TCK spec text also references
`application/a2a+json`; the pinned TCK with media version 1.0.0 expects `application/json`,
which now matches.)

### 4.2 RC-6 — message:send response semantics — VERIFIED for JSON-RPC, NOT for HTTP+JSON

- **JSON-RPC (verified):** `SendMessage` immediate completion returns
  `{"result":{"message":{messageId, contextId, role:ROLE_AGENT, parts:[…], taskId}}}`.
  TCK `DM-MSG-001` jsonrpc passes the Message-shape check (it fails only on the test-harness
  text echo `research: TCK artifact test` vs expected `Direct message response` — RC-5).
  `CORE-SEND-001` jsonrpc PASS.
- **HTTP+JSON (NOT verified / still defective):** `POST /a2a/message:send` returns a **flat**
  Message (`{messageId, contextId, role, parts, taskId}`) instead of the spec-required
  `{"message":{…}}` wrapper. This is RC-13. It causes DM-MSG-001/002, DM-PART-001,
  DM-SERIAL-004, DM-STATUS-001, DM-TASK-001/002, CORE-SEND-001, CORE-EXECUTION-MODE-001/002,
  HTTP_JSON-FMT-001 to FAIL on httpjson. The asynchronous Task case is also flat
  (`taskFromRecord`/`taskFromExecutionResult`) where `{"task":{…}}` is required.

**Conclusion:** RC-6 is only partially remediated. The Task→Message distinction is correct for
JSON-RPC; the HTTP+JSON envelope must additionally be wrapped. This is the top remediation
item for the next phase.

---

## 5. Data provenance and reproducibility

- Forge baseline: `origin/main` @ `2fd3dcf` (Phase 25), branch `work/a2a-v1-conformance`.
- TCK: `a2aproject/a2a-tck` @ `5e6f37c2d38eb3d7684686243c34d365c83df49b`, unmodified.
- TCK runs: `/tmp/kilo-a2a-tck/run_tck.py` with `--media-type-spec-version 1.0.0`;
  transports `jsonrpc` and `http_json`; each run twice.
- Raw artifacts preserved in `evidence/phase26/`: `*{run1,run2}_log`, `*_junit.xml`,
  `*_compatibility.json`, `*_compatibility.html`, `*_tck_report.html`, plus MUST-level runs.
- Environment: PHP 8.5.13, Python 3.13.5, pytest 9.2.0, macOS 27.2.1 arm64.
- Reproducibility: Run 1 and Run 2 produced identical pytest counts and identical requirement
  FAIL sets for both transports.

### Infrastructure note

One HTTP+JSON MUST run initially reported 225 `httpx.ConnectError` errors because the PHP
built-in server had crashed mid-run (connection refused). After restarting server+worker with a
fresh SQLite store, the run completed cleanly (15 failed / 43 passed / 171 skipped / 34
deselected), matching Run 2. The 225-error result was an infrastructure failure, not a protocol
result, and is discarded. This server-stability observation is recorded for the next phase.

---

## 6. Streaming cross-reference

`STREAM-ORDER-001` fails on both transports (`statusUpdate` event shape/ordering). It is
investigated separately in `../streaming/AUDIT-STREAMING-SEMANTICS.md` and is **not** folded into the RC-13
envelope root cause (it concerns streaming event frames, not the unary message:send envelope).

---

**End of MUST matrix.** 115 MUST requirements: 35 PASS, 19 FAIL, 38 SKIPPED, 7 MANUAL,
16 NOT TESTED. This matrix is the authoritative MUST conformance source for Phase 26.

---

## 7. Post-fix verification (Phase 29.3)

### 7.1 Historical baseline (preserved, unchanged)

The Phase 26 `must_merged.json` (`audit/a2a-v1/tck/evidence/phase26/must_merged.json`)
remains the authoritative pre-fix baseline: 19 distinct MUST requirements FAIL on at least one
transport (HTTP+JSON 17, JSON-RPC 7; union 19). It has NOT been modified.

### 7.2 Post-fix TCK results (committed evidence, Phase 27)

Source: `audit/a2a-v1/tck/evidence/phase27/`. No TCK reruns were performed in this phase.

| Transport | Media version | PASS | FAIL | SKIPPED | Evidence |
|---|---|---:|---:|---:|---|
| JSON-RPC | 1.0.1 | 62 | 8 | 193 | `evidence/phase27/jsonrpc_full_postfix.log` |
| HTTP+JSON | 1.0.0 | 58 | 8 | 197 | `evidence/phase27/httpjson_full_postfix_1.0.0.log` |
| HTTP+JSON | 1.0.1 | 56 | 10 | 197 | `evidence/phase27/httpjson_full_postfix_1.0.1.log` |

The 8/8/10 FAIL counts include SHOULD-level failures (CARD-CACHE-001, CARD-CACHE-002 on all
runs; HTTP_JSON-SVC-001 only on @1.0.1). The MUST-level failures are only:

- DM-ART-001 (FAIL on jsonrpc and http_json)
- DM-MSG-001 (FAIL on jsonrpc and http_json)

### 7.3 Post-fix requirement-level status (19 original MUST failures)

Post-fix aggregation: `audit/a2a-v1/tck/evidence/phase27/must_merged_postfix.json`.
The aggregation includes provenance metadata identifying the TCK commit, the three source
logs, and the transport/media version for each run.

| Requirement ID | Post-fix http_json | Post-fix jsonrpc | TCK outcome | Forge assessment |
|---|---|---|---|---|
| CORE-CAP-001 | PASS | PASS | PASS | Resolved (RC-8) |
| CORE-CAP-003 | ? | PASS | PASS | Resolved (RC-9) |
| CORE-EXECUTION-MODE-001 | PASS | PASS | PASS | Resolved (RC-13) |
| CORE-EXECUTION-MODE-002 | PASS | PASS | PASS | Resolved (RC-13) |
| CORE-MULTI-004 | PASS | PASS | PASS | Resolved (RC-7) |
| CORE-SEND-001 | PASS | PASS | PASS | Resolved (RC-13) |
| DM-ART-001 | FAIL | FAIL | FAIL | NON-FORGE ISSUE (probable TCK/spec interpretation conflict) |
| DM-MSG-001 | FAIL | FAIL | FAIL | NON-FORGE ISSUE (probable TCK fixture mismatch) |
| DM-MSG-002 | PASS | PASS | PASS | Resolved (RC-13) |
| DM-PART-001 | PASS | PASS | PASS | Resolved (RC-13) |
| DM-SERIAL-004 | PASS | PASS | PASS | Resolved (RC-13) |
| DM-STATUS-001 | PASS | PASS | PASS | Resolved (RC-13) |
| DM-TASK-001 | PASS | PASS | PASS | Resolved (RC-13) |
| DM-TASK-002 | PASS | PASS | PASS | Resolved (RC-13) |
| HTTP_JSON-FMT-001 | PASS | ? | PASS | Resolved (RC-13) |
| HTTP_JSON-STATUS-001 | PASS | ? | PASS | Resolved (RC-8) |
| JSONRPC-SSE-002 | ? | PASS | PASS | Resolved (RC-8) |
| STREAM-ORDER-001 | PASS | PASS | PASS | PASS in post-fix TCK runs; not listed among failed requirements. The original root cause was not independently re-verified in this evidence phase. |
| STREAM-SUB-004 | PASS | PASS | PASS | Resolved (RC-10) |

### 7.4 DM-ART-001 (NON-FORGE ISSUE, probable)

- Actual failing test IDs: `TestTextArtifact.test_task_has_text_artifact`,
  `TestFileArtifact.test_task_has_file_artifact`,
  `TestFileUrlArtifact.test_task_has_file_url_artifact`,
  `TestDataArtifact.test_task_has_data_artifact`,
  `TestMessageResponse.test_returns_message_with_text_part` (jsonrpc and http_json).
- TCK `extract_artifacts()` only inspects `result.task.artifacts`; Forge returns the artifact
  via the immediate `Message` (RC-6 behavior). A2A v1.0.0 §4.1.6 permits a `Message` response
  containing parts, so this is a TCK/specification interpretation conflict, not a Forge defect.
- Whether `GetTask` resolves it is NOT verified; no claim made.
- Confidence: probable, not confirmed. External clarification pending.

### 7.5 DM-MSG-001 (NON-FORGE ISSUE, probable)

- Exact TCK expected literal: `'Direct message response'`.
- Actual ResearcherExecutor response: `'research: TCK artifact test'`.
- Forge returns the executor's response verbatim; the mismatch is a TCK fixture/harness
  expectation, not a Forge defect.
- Confidence: probable, not confirmed. External clarification pending.

### 7.6 Remaining unverified

- RC-11 (CORE-SEND-002) and RC-12 (CORE-MULTI-006) remain SKIPPED/unverified; not fixed,
  not classified as Forge defects in this phase.
- CARD-CACHE-001/002 (SHOULD) and HTTP_JSON-SVC-001 (SHOULD, @1.0.1 only) are out of the
  19-requirement MUST set.

### 7.7 Important distinction

TCK test outcomes (PASS/FAIL/SKIPPED) and Forge defect assessments (Resolved / NON-FORGE ISSUE)
are different things. A requirement can have a TCK FAIL result while being assessed as a
non-Forge issue. This matrix records both separately.
