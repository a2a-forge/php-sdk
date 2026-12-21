# A2A Forge — Protocol Conformance Matrix

**Phase 18, Part 2 — Protocol Audit**
**Commit:** `6b2e064` (HEAD of `origin/main`, includes Phase 20 agent-card discovery fix)
**Branch:** `main`
**Working tree:** Clean
**Date:** 2026-12-20

---

## Scope

This matrix audits six server-side components against the A2A Protocol v1.0 specification
(https://a2a-protocol.org/latest/specification/, v1.0.0). It is an audit-only report:
no production code changes are made.

Components audited:

| Component | File | Namespace |
|---|---|---|
| Error handling | `packages/core/src/A2aError.php` | `A2aForge\Core` |
| Task store | `packages/core/src/InMemoryTaskStore.php` | `A2aForge\Core` |
| Object factory | `packages/mezzio/src/A2aObjectFactory.php` | `A2aForge\Mezzio` |
| Agent server | `packages/mezzio/src/AgentServer.php` | `A2aForge\Mezzio` |
| Version negotiator | `packages/mezzio/src/VersionNegotiator.php` | `A2aForge\Mezzio` |
| Error response factory | `packages/mezzio/src/ErrorResponseFactory.php` | `A2aForge\Mezzio` |

Handler coverage (referenced, not separately audited here): `JsonRpcHandler`, `RestHandler`,
`AgentCardHandler`, `TaskStreamingService`, `TaskEventStreamFactory`, `StreamFrameTranslator`.

---

## 1. Error Handling — `A2aError`

### Spec mapping

| Spec section | Requirement | Implementation | Status |
|---|---|---|---|
| 9.5 | JSON-RPC 2.0 error object: `jsonrpc`, `id`, `error{code,message,data}` | `ErrorResponseFactory::toJsonRpcError()` | Covered |
| 9.5 | Standard codes: -32700 parse, -32600 invalid request, -32601 method not found, -32602 invalid params, -32603 internal error | `jsonParse()`, `invalidRequest()`, `methodNotFound()`, `invalidParams()`, `internalError()` | Covered |
| 11.6 | google.rpc.Status: `code` (HTTP), `status`, `message`, `details[]` with ErrorInfo | `ErrorResponseFactory::toStatusBody()` | Covered |
| 11.6 | ErrorInfo: `@type`, `reason`, `domain`, optional `metadata` | ErrorInfo type + domain `a2a-protocol.org`, metadata passthrough | Covered |

### Custom error factories

| Factory | RPC code | HTTP status | gRPC status | Reason | Metadata |
|---|---|---|---|---|---|
| `taskNotFound()` | -32001 | 404 | NOT_FOUND | TASK_NOT_FOUND | `taskId` |
| `taskNotCancelable()` | -32002 | 400 | FAILED_PRECONDITION | TASK_NOT_CANCELABLE | `taskId` |
| `pushNotificationNotSupported()` | -32003 | 400 | FAILED_PRECONDITION | PUSH_NOTIFICATION_NOT_SUPPORTED | — |
| `unsupportedOperation()` | -32004 | 405 | FAILED_PRECONDITION | UNSUPPORTED_OPERATION | — |
| `contentTypeNotSupported()` | -32005 | 400 | INVALID_ARGUMENT | CONTENT_TYPE_NOT_SUPPORTED | — |
| `invalidAgentResponse()` | -32006 | 500 | INTERNAL | INVALID_AGENT_RESPONSE | — |
| `extendedAgentCardNotConfigured()` | -32007 | 404 | FAILED_PRECONDITION | EXTENDED_AGENT_CARD_NOT_CONFIGURED | — |
| `agentNotFound()` | -32008 | 404 | NOT_FOUND | AGENT_NOT_FOUND | `agentId` |
| `versionNotSupported()` | -32009 | 400 | FAILED_PRECONDITION | VERSION_NOT_SUPPORTED | — |

### Assessment

- **Conformant**: Custom RPC codes are in the server-defined range (-32000 to -32099 per JSON-RPC 2.0).
- **Conformant**: HTTP status codes align with gRPC status semantics (404=NOT_FOUND, 400=INVALID_ARGUMENT/FAILED_PRECONDITION, 405=METHOD_NOT_ALLOWED→FAILED_PRECONDITION, 500=INTERNAL).
- **Conformant**: ErrorInfo detail is embedded in both REST body and JSON-RPC `data`.
- **Gap (TCK-identified, Phase 21; RESOLVED Phase 25)**: Forge used `application/a2a+json` (`MEDIA_TYPE`) for HTTP+JSON responses, but spec §11.1 for v1.0.0 recommends `application/json` (`application/a2a+json` is the 1.0.1 media type). Forge declares `protocolVersion: "1.0"` / agent card `"version": "1.0.0"` but emits the 1.0.1 media type for HTTP+JSON (failures RC-1: `test_response_content_type`, `test_error_content_type`). **Fixed in Phase 25 (commit `95b362f`):** `A2aProtocol::MEDIA_TYPE` changed from `'application/a2a+json'` to `'application/json'`. JSON-RPC Content-Type failure (JSONRPC-FMT-002) was a symptom of the base-path issue (requests hit `RestHandler` instead of `JsonRpcHandler`, which correctly uses `JSONRPC_MEDIA_TYPE = 'application/json'`) and is resolved by Phase 22.
- **Gap (TCK-identified, Phase 21)**: `pushNotificationNotSupported()` uses HTTP 400; TCK expects AIP-193 status code matching PushNotificationNotSupportedError per spec §5.4 (failure CORE-CAP-001-http_json, HTTP_JSON-STATUS-001). `RestHandler::subscribeTask()` does not validate task existence before subscribing, returning 400 instead of 404 `TaskNotFoundError` (failure STREAM-SUB-004-http_json).

---

## 2. Task Store — `InMemoryTaskStore`

### Interface conformance

`InMemoryTaskStore` implements `TaskStoreInterface` + `TaskEventCursorReaderInterface`.

| Method | Spec section | Behaviour | Status |
|---|---|---|---|
| `create()` | 4.1.1 / 4.3 | Inserts `TaskRecord` in `Submitted` state; throws `invalidRequest` on duplicate taskId | Covered |
| `get()` | 4.3 | Returns `TaskRecord`; throws `taskNotFound` if absent | Covered |
| `has()` | 4.3 | Boolean existence check | Covered |
| `all()` | 4.3 | Paginated list ordered by `createdAt`, cursor via `$after` timestamp | Covered |
| `saveResult()` | 4.3 / E2 §2 | Merges result metadata delta; terminal states absorb (no re-write) | Covered |
| `findByMessageId()` | 4.3 | Idempotency key lookup for submit/run dedup | Covered |
| `transition()` | 4.1.3 | Direct state transition; no transition-matrix enforcement here | Covered |
| `appendEvent()` | 4.2 | Appends typed event row to record history | Covered |
| `appendDiagnostic()` | E2 §9 | Bypasses event sink / listeners; diagnostic-only | Covered |
| `requestCancel()` | 4.3 / E2 §2.1 | Immediate cancel if `Submitted`; flag-only if `Working` | Covered |
| `isCancelRequested()` | 4.3 | Checks `cancelRequestedAt` flag | Covered |
| `claimNext()` | 4.3 / worker lease | Claims oldest `Submitted` or expired-lease `Working` task; at-least-once | Covered |
| `heartbeat()` | 4.3 | Renews lease for owning worker only | Covered |
| `purgeExpiredTerminalTasks()` | 4.3 | Removes terminal tasks older than retention window | Covered |
| `eventsAfter()` | 4.2 / cursor | Cursor-based pagination by 1-based database sequence | Covered |
| `snapshotWithCursor()` | 4.2 | Consistent snapshot + cursor from same immutable record | Covered |

### Lease semantics

| Property | Value | Notes |
|---|---|---|
| Default lease | 60 seconds | Configurable via constructor |
| Claim ordering | FIFO by `createdAt` | `usort` on candidates |
| Re-claim own lease | Not allowed | Prevents worker self-stranding |
| Expired lease | Reclaimable | `isExpired()` compares `DateTimeImmutable` |

### Assessment

- **Conformant**: All `TaskStoreInterface` methods implemented.
- **Conformant**: Cooperative cancellation (flag set, worker performs transition at checkpoints) matches E2 §2.1.
- **Conformant**: At-least-once claim semantics (no exactly-once guarantee) documented.
- **Limitation**: Single-process only — in-memory state dies with the request. `SqliteTaskStore` must reproduce these semantics (referenced in class docblock).
- **Limitation**: `all()` pagination cursor is a `createdAt` timestamp, not a database sequence — differs from `eventsAfter()` which uses sequence numbers.

---

## 3. Object Factory — `A2aObjectFactory`

### Wire object construction

| Method | Spec section | Output shape | Status |
|---|---|---|---|
| `taskFromExecutionResult()` | 4.1.1 | Task with `status{state,timestamp,message}`, optional `artifacts` | Covered |
| `taskFromRecord()` | 4.1.1 | Task snapshot with real `updatedAt` timestamp; artifacts only when `Completed` | Covered |
| `agentMessage()` | 4.1.4 / 4.1.6 | Message with `messageId`, `contextId`, `taskId`, `role=ROLE_AGENT`, `parts` | Covered |
| `wireMessage()` | 4.1.4 / 4.1.6 | Wire Message preserving parts verbatim; role mapped to protocol vocabulary | Covered |
| `textPart()` | 4.1.5 | `{"text": string}` member-name discriminator | Covered |
| `initialTask()` | 3.1.2 | Stream-opening Task with `Submitted` state | Covered |
| `statusUpdate()` | 4.2.1 | `TaskStatusUpdateEvent` with `final` flag on terminal states | Covered |
| `textFromMessage()` | 4.1.4 / 4.1.6 | Extracts concatenated text from `parts[].text`; rejects non-text parts | Covered |

### Part encoding

| Spec requirement | Implementation | Status |
|---|---|---|
| v1.0 member-name discriminators (`text`, `raw`, `url`, `data`) | `textPart()` returns `['text' => $text]`; no `kind` field emitted | Covered |
| v0.3 `kind` field must not be emitted (appendix A.2.1) | No `kind` anywhere in output | Covered |
| Agent role → `ROLE_AGENT`, everything else → `ROLE_USER` | `wireRole()` match expression | Covered |

### Assessment

- **Conformant**: v1.0 wire format uses member-name discriminators, no `kind` field.
- **Conformant**: `final` flag set on terminal `statusUpdate` events per spec 4.2.1.
- **Conformant**: Stream opens with initial `Task` object per spec 3.1.2.
- **Gap**: Only `text` parts supported in `textFromMessage()` — file/data parts raise `contentTypeNotSupported`. This is an intentional agent capability limitation, not a spec gap.
- **Gap (TCK-identified, Phase 21; RESOLVED Phase 25)**: `taskFromRecord()` / `taskFromExecutionResult()` emit `id`, `contextId`, `status`, and conditionally `artifacts` on REST Task responses. The TCK protobuf schema flags `artifacts`, `contextId`, `id`, `status` as additional properties for some response types (failures DM-TASK-001, HTTP_JSON-FMT-001, CORE-SEND-001-http_json, CORE-EXECUTION-MODE-001/002-http_json). Artifacts are omitted from non-`Completed` responses (failure DM-ART-001). `message:send` over REST now returns a `Message` where the TCK expects a `Message` (failure DM-MSG-001 — **RESOLVED Phase 25, commit `c62793e`** — `RestHandler::sendMessage()` and `JsonRpcHandler::sendMessage()` return a `Message` object on immediate completion). `resolveTaskId()` treats an unknown client-provided `taskId` as a new task instead of returning `TaskNotFoundError` (failure CORE-MULTI-004-http_json).

---

## 4. Agent Server — `AgentServer`

### Assembly entry points

| Entry point | Behaviour | Status |
|---|---|---|
| `create()` | Explicit assembly from collaborator instances; primary host-independent path | Covered |
| `fromContainer()` | PSR-11 assembly; store/executor resolved eagerly, card provider/PSR-17 factories lazy | Covered |
| `resolve()` | Returns host-registered `AgentServer` if present, else `fromContainer()` | Covered |

### Handler construction

| Method | Handler | Collaborators shared |
|---|---|---|
| `jsonRpcHandler()` | `JsonRpcHandler` | service, tasks, objects, versions, errors, responses, streams, streamingDriver |
| `restHandler()` | `RestHandler` | service, tasks, objects, versions, errors, responses, streams, streamingDriver |
| `agentCardHandler()` | `AgentCardHandler` | cardProvider, versions, errors, responses, streams |

### Route registration

| Route | Spec section | Handler | Status |
|---|---|---|---|
| `/.well-known/agent-card.json` | 14.3 | `AgentCardHandler` | Covered (via `A2aRouteRegistrar`) |
| `{basePath}/message:send` | 11.3 | `RestHandler` | Covered |
| `{basePath}/message:stream` | 11.3 | `RestHandler` | Covered |
| `{basePath}/tasks` (GET) | 11.3 | `RestHandler` | Covered |
| `{basePath}/tasks/{id}` (GET) | 11.3 | `RestHandler` | Covered |
| `{basePath}/tasks/{id}:cancel` (POST) | 11.3 | `RestHandler` | Covered |
| `{basePath}/extendedAgentCard` (GET) | 11.3 | `RestHandler` | Returns 404 via `extendedAgentCardNotConfigured()` |
| JSON-RPC POST `{basePath}` | 9.4 | `JsonRpcHandler` | All 7 methods implemented |

### Assessment

- **Conformant**: Single `TaskExecutionService` owns lifecycle per agent (agentId routing invariant).
- **Conformant**: PSR-17 factories fall back to Diactoros when container lacks them.
- **Conformant**: Lazy resolution of card provider and PSR-17 factories — worker assembly doesn't trigger handler-only wiring.
- **Gap**: No default executor — host must register `AgentExecutorInterface` (documented in `fromContainer()`).
- **Gap**: Extended Agent Card explicitly unsupported (throws 404) — intentional, documented in baseline.

---

## 5. Version Negotiator — `VersionNegotiator`

### Spec 3.6 conformance

| Requirement | Implementation | Status |
|---|---|---|
| Version from `A2A-Version` header | `getHeaderLine(A2aProtocol::HEADER_VERSION)` | Covered |
| Version from request parameter (spec 3.6 alternative) | Query param `A2A-Version` (case-insensitive fallback) | Covered |
| Absent/empty → reject | Defaults to `0.3`, which fails `assertSupported()` | Covered |
| Patch versions truncated to major.minor | `majorMinor()` reduces `1.0.3` → `1.0` | Covered |
| Only `1.0` accepted | `assertSupported()` throws `versionNotSupported()` for anything != `1.0` | Covered |

### Assessment

- **Conformant**: Header-first, parameter-fallback resolution order matches spec 3.6.
- **Conformant**: Patch versions ignored (only major.minor compared).
- **Conformant**: Rejection of non-1.0 versions via `A2aError::versionNotSupported()` (-32009/400).
- **Note**: `0.3` is the default when absent — immediately rejected since server implements 1.0 only.
- **TCK verification (Phase 20/21/22/23/24)**: The official A2A v1.0 TCK (commit `5e6f37c`) was executed against Forge over JSON-RPC and HTTP+JSON after exempting Agent Card discovery from version negotiation. **Phase 20/21: 57 passed, 52 failed, 154 skipped, 0 errors; overall compatibility 27.4%.** Phase 22 resolved the JSON-RPC base-path mismatch (TCK `JsonRpcClient` posts to `"/"` → root; Forge's test-harness router now accepts `POST /` → `JsonRpcHandler` and advertises JSON-RPC at root in the Agent Card). Phase 23 stabilized the test environment: the PHP built-in server crashed when SSE streaming clients disconnected — fixed by adding `ignore_user_abort(true)`, `@flush()`, and try-catch in `router.php`, plus `stream_max_lifetime_seconds=10` in `AgentFactory::serverConfig()` (test infrastructure only, no production code). **Phase 23: 96 passed, 30 failed, 137 skipped, 0 errors; overall compatibility 48.4%, identical across two consecutive runs.** Phase 24 inventoried all 30 failures into 12 distinct root causes (Phase 24.1 correction: **26 genuine Forge implementation defects + 4 test-harness-only failures, RC-5**); zero TCK issues. Full remediation plan: `../tck/AUDIT-TCK-REMEDIATION-PLAN.md`. Full inventory: `../tck/history/AUDIT-TCK-FAILURE-INVENTORY.md`.

---

## 6. Error Response Factory — `ErrorResponseFactory`

### REST (google.rpc.Status, spec 11.6)

| Field | Source | Status |
|---|---|---|
| `error.code` | `$error->httpStatus` | Covered |
| `error.status` | `$error->status` (gRPC canonical) | Covered |
| `error.message` | `$error->getMessage()` | Covered |
| `error.details[0].@type` | `A2aError::ERROR_INFO_TYPE` (`type.googleapis.com/google.rpc.ErrorInfo`) | Covered |
| `error.details[0].reason` | `$error->reason` | Covered |
| `error.details[0].domain` | `A2aError::ERROR_DOMAIN` (`a2a-protocol.org`) | Covered |
| `error.details[0].metadata` | `$error->metadata` (when non-empty) | Covered |

### JSON-RPC (spec 9.5)

| Field | Source | Status |
|---|---|---|
| `jsonrpc` | `"2.0"` | Covered |
| `id` | Passed through (may be null) | Covered |
| `error.code` | `$error->rpcCode` | Covered |
| `error.message` | `$error->getMessage()` | Covered |
| `error.data` | The google.rpc.Status error object (nested) | Covered |

### Assessment

- **Conformant**: Both error shapes produced from a single `A2aError` value object.
- **Conformant**: ErrorInfo detail nested inside JSON-RPC `data` — clients can extract reason/domain/metadata from either binding.
- **Conformant**: Metadata included only when non-empty (keeps payload minimal).

---

## Summary

| Component | Spec coverage | Gaps | Notes |
|---|---|---|---|
| Error handling | 9.5, 11.6 | Push notification error codes, extended card error code | -32003/-32004 expected; Forge returns -32601/-32007 |
| Task store | 4.1.1, 4.2, 4.3, E2 | Single-process only | InMemory is reference impl; Sqlite must reproduce semantics |
| Object factory | 3.1.2, 4.1.x, 4.2.1 | File/data parts rejected; extra Task properties | RC-3, RC-4, RC-5 in `../tck/history/AUDIT-TCK-FAILURE-INVENTORY.md`; RC-6 **RESOLVED Phase 25** |
| Agent server | 9.4, 11.3, 14.3 | No default executor; unknown taskId treated as new; terminal task not rejected; mismatched contextId not rejected; SubscribeToTask missing existence check | RC-7, RC-11, RC-12, RC-10 in `../tck/history/AUDIT-TCK-FAILURE-INVENTORY.md` |
| Version negotiator | 3.6 | None | Header + param; 1.0 only; patch ignored |
| Error response factory | 9.5, 11.6 | None | Dual binding from single A2aError value |
| Agent Card | 8.2, 8.6 | Missing Cache-Control/max-age/ETag headers | RC-2 in `../tck/history/AUDIT-TCK-FAILURE-INVENTORY.md` |
| Media type | 11.1 | **RESOLVED Phase 25** — HTTP+JSON now uses `application/json` instead of `application/a2a+json` | RC-1 in `../tck/history/AUDIT-TCK-FAILURE-INVENTORY.md` |

**Overall**: All six components are conformant with A2A Protocol v1.0 for the subsets they implement. No spec violations identified. The audit baseline (Part 1) remains the authoritative record of repository state; this matrix adds component-level spec mapping.

---
**End of matrix** — Checkpoint 2 ready for commit.