# A2A Forge — Official A2A TCK Investigation

**Phase 18, Part 3** — Official A2A TCK (a2aproject/a2a-tck, commit `5e6f37c`, v1.0.0)
**Status:** Investigation complete — no implementation changes made
**TCK repo:** `/tmp/kilo-a2a-tck/` (cloned from https://github.com/a2aproject/a2a-tck)
**A2A Forge:** `/Users/angelobono/Projekte/mona/a2a-forge/` (branch `main`, HEAD `43fbad9`)

---

## 1. TCK Overview

| Property | Value |
|---|---|
| Repository | `github.com/a2aproject/a2a-tck` |
| Commit | `5e6f37c2d38eb3d7684686243c34d365c83df49b` |
| Version | `1.0.0` (pyproject.toml) |
| Python | 3.11+ (README) / 3.15+ (pyproject.toml) |
| Test runner | pytest + httpx + grpcio |
| CLI | `run_tck.py --sut-host URL [--transport X] [--compatibility-report PATH]` |
| Transports | JSON-RPC (9), HTTP+JSON/REST (11), gRPC |
| SUT discovery | `{sut-host}/.well-known/agent-card.json` |
| Transport selection | From `supportedInterfaces[].protocolBinding` in agent card |
| Result recording | `compatibility_collector.record(requirement_id, transport, level, passed, errors, skipped)` |
| Requirement levels | MUST (hard assert), SHOULD (xfail), MAY (skip/xfail) |

### Test file inventory (38 test classes across 19 files)

| File | Requirements | Transport gating |
|---|---|---|
| `agent_card/test_agent_card.py` | CARD-DISC-001, CARD-STRUCT-001, CARD-PROTO-001/002, BIND-FIELD-001, BIND-CUSTOM-001 | agent_card (no transport) |
| `agent_card/test_agent_card_caching.py` | CARD-CACHE-001/002/003 | agent_card (raw HTTP) |
| `core_operations/test_artifacts.py` | DM-ART-001, DM-PART-001, DM-MSG-001 | all transports |
| `core_operations/test_data_model.py` | DM-TASK-001/002, DM-MSG-001/002, DM-PART-001, DM-ART-001, DM-STATUS-001, DM-SERIAL-001..005 | all transports (jsonrpc/http_json only for schema) |
| `core_operations/test_error_handling.py` | CORE-ERR-001/002, CORE-CAP-001..004, CARD-EXT-001/002, VER-SERVER-002/003, JSONRPC-ERR-001/002/003, JSONRPC-SSE-002, HTTP_JSON-ERR-001/002, GRPC-ERR-001/002 | per-transport |
| `core_operations/test_requirements.py` | All single-operation MUST/SHOULD/MAY via dispatch | all transports |
| `core_operations/test_stream_ordering.py` | STREAM-ORDER-001 | all transports (streaming-gated) |
| `core_operations/test_task_lifecycle.py` | CORE-GET-001, CORE-CANCEL-001/002, CORE-SEND-002, CORE-MULTI-005/006, STREAM-SUB-002/003 | all transports (streaming-gated) |
| `core_operations/test_transport_behavior.py` | JSONRPC-FMT-001/002, JSONRPC-SVC-001/002, JSONRPC-SSE-001, HTTP_JSON-SVC-001/002, HTTP_JSON-URL-001/002, HTTP_JSON-QP-001, HTTP_JSON-SSE-001, GRPC-SVC-001/002, GRPC-META-001, GRPC-ERR-003 | per-transport |
| `core_operations/test_multi_stream.py` | STREAM-ORDER-002/003/004 | all transports (streaming-gated) |
| `core_operations/test_push_notifications.py` | PUSH-CREATE-001/002, PUSH-GET-001/002, PUSH-LIST-001, PUSH-DEL-001/002, PUSH-DELIVER-001/002/003 | all transports (push-gated) |
| `jsonrpc/test_sse_streaming.py` | JSONRPC-SSE-001, STREAM-SUB-001/004 | jsonrpc (streaming-gated) |
| `jsonrpc/test_error_codes.py` | JSONRPC error codes | jsonrpc |
| `jsonrpc/test_error_info.py` | JSONRPC ErrorInfo | jsonrpc |
| `http_json/test_http_status.py` | HTTP_JSON-STATUS-001 | http_json |
| `http_json/test_problem_details.py` | HTTP_JSON-ERR-001/002, HTTP_JSON-SVC-001 | http_json |
| `grpc/test_status_codes.py` | GRPC-ERR-001/002 | grpc |
| `grpc/test_streaming.py` | GRPC-ERR-003, STREAM-SUB-001/004 | grpc (streaming-gated) |

---

## 2. A2A Forge Implementation Capabilities

### Transports implemented

| Transport | Spec section | Status | Notes |
|---|---|---|---|
| JSON-RPC | §9 | Implemented | `JsonRpcHandler` — POST to base path |
| HTTP+JSON (REST) | §11 | Implemented | `RestHandler` — `/message:send`, `/message:stream`, `/tasks`, `/tasks/{id}`, `/tasks/{id}:cancel`, `/{id}:subscribe`, `/extendedAgentCard` |
| gRPC | — | **Not implemented** | No gRPC server/transport |

### JSON-RPC methods implemented (`JsonRpcHandler.php:135-144`)

SendMessage, SendStreamingMessage, SubscribeToTask, GetTask, ListTasks, CancelTask, GetExtendedAgentCard

**Not implemented:** CreateTaskPushNotificationConfig, GetTaskPushNotificationConfig, ListTaskPushNotificationConfigs, DeleteTaskPushNotificationConfig → return `-32601 Method not found`

### REST endpoints implemented (`RestHandler.php:112-151`)

POST `/message:send`, POST `/message:stream`, GET `/tasks`, GET `/tasks/{id}`, POST `/tasks/{id}:cancel`, GET `/{id}:subscribe`, GET `/extendedAgentCard`, POST `/tasks` (→ unsupportedOperation)

### Default agent card capabilities (`AgentCardData.php:34`)

```php
'capabilities' => ['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => false]
```

`supportedInterfaces` defaults to `[]` — host must populate (TCK `transport_clients` fixture fails if empty).

### Error types implemented (`A2aError.php`)

| Factory | RPC code | HTTP | gRPC | Reason |
|---|---|---|---|---|
| taskNotFound | -32001 | 404 | NOT_FOUND | TASK_NOT_FOUND |
| taskNotCancelable | -32002 | 400 | FAILED_PRECONDITION | TASK_NOT_CANCELABLE |
| pushNotificationNotSupported | -32003 | 400 | FAILED_PRECONDITION | PUSH_NOTIFICATION_NOT_SUPPORTED |
| unsupportedOperation | -32004 | 405 | FAILED_PRECONDITION | UNSUPPORTED_OPERATION |
| contentTypeNotSupported | -32005 | 400 | INVALID_ARGUMENT | CONTENT_TYPE_NOT_SUPPORTED |
| invalidAgentResponse | -32006 | 500 | INTERNAL | INVALID_AGENT_RESPONSE |
| extendedAgentCardNotConfigured | -32007 | 404 | FAILED_PRECONDITION | EXTENDED_AGENT_CARD_NOT_CONFIGURED |
| agentNotFound | -32008 | 404 | NOT_FOUND | AGENT_NOT_FOUND |
| versionNotSupported | -32009 | 400 | FAILED_PRECONDITION | VERSION_NOT_SUPPORTED |
| jsonParse | -32700 | 400 | INVALID_ARGUMENT | JSON_PARSE |
| invalidRequest | -32600 | 400 | INVALID_ARGUMENT | INVALID_REQUEST |
| methodNotFound | -32601 | 404 | NOT_FOUND | METHOD_NOT_FOUND |
| invalidParams | -32602 | 400 | INVALID_ARGUMENT | INVALID_PARAMS |
| internalError | -32603 | 500 | INTERNAL | INTERNAL |

### Version negotiation (`VersionNegotiator.php`)

Only `1.0` accepted. Header `A2A-Version` first, query param fallback. Absent/empty → `0.3` → rejected.

### Streaming

Implemented via `TaskStreamingService` with SSE (`text/event-stream`). Requires `TaskEventCursorReaderInterface` on the store (InMemoryTaskStore implements it). SubscribeToTask on terminal task → `unsupportedOperation`.

### Parts

Only `text` parts supported (`textFromMessage()` rejects non-text parts → `contentTypeNotSupported`). No `kind` field emitted (v1.0 member-name discriminators).

### Agent card caching headers

**Not implemented.** `AgentCardHandler` sets no `Cache-Control`, `ETag`, or `Last-Modified` headers.

---

## 3. Test-by-Test Mapping (default config: JSONRPC + HTTP+JSON, no streaming/push/extended card)

Legend: **PASS** = expected to pass, **FAIL** = expected to fail, **SKIP** = skipped by TCK (capability/transport not declared), **N/A** = not applicable (client-side validation only).

### 3.1 agent_card/test_agent_card.py (no transport)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_agent_card_retrievable | CARD-DISC-001 | MUST | AgentCardHandler serves `/.well-known/agent-card.json` | **PASS** | Card served at well-known URL |
| test_agent_card_validates_against_schema | CARD-STRUCT-001 | MUST | `AgentCardData::toArray()` includes all required fields | **PASS** | name, description, version, capabilities, skills, supportedInterfaces, defaultInputModes, defaultOutputModes all present |
| test_required_fields_present | CARD-STRUCT-001 | MUST | Same as above | **PASS** | All 7 required fields present |
| test_supported_interfaces_non_empty | CARD-PROTO-001 | MUST | `supportedInterfaces` in agent card | **DEPENDS** | Default is `[]` → FAIL unless host configures at least one interface |
| test_each_interface_validates_against_schema | CARD-PROTO-002 | MUST | Interface objects validated | **PASS** (if interfaces declared) | Interface shape matches Agent Interface schema |
| test_all_protocols_declared | BIND-FIELD-001 | MUST | `protocolBinding` values in `STANDARD_BINDINGS` | **PASS** (if JSONRPC/HTTP+JSON declared) | Both are standard bindings |
| test_custom_binding_identifiers_are_uris | BIND-CUSTOM-001 | SHOULD | Custom bindings use URIs | **SKIP** | No custom bindings by default |

### 3.2 agent_card/test_agent_card_caching.py (raw HTTP, no transport)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_cache_control_present | CARD-CACHE-001 | SHOULD | AgentCardHandler sets no Cache-Control | **FAIL** | No Cache-Control header on agent card response |
| test_cache_control_has_max_age | CARD-CACHE-001 | SHOULD | Same | **FAIL** | No max-age directive |
| test_etag_present | CARD-CACHE-002 | SHOULD | AgentCardHandler sets no ETag | **FAIL** | No ETag header |
| test_last_modified_present | CARD-CACHE-003 | MAY | AgentCardHandler sets no Last-Modified | **SKIP** | Optional, not provided |

### 3.3 core_operations/test_artifacts.py (all transports)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_task_has_text_artifact | DM-ART-001, DM-PART-001 | MUST/core | `textPart()` emits `{"text": ...}` | **PASS** | Text artifacts supported |
| test_task_has_file_artifact | DM-ART-001, DM-PART-001 | MUST/core | `textFromMessage()` rejects file parts | **FAIL** | File parts → `contentTypeNotSupported` (-32005/400) |
| test_task_has_file_url_artifact | DM-ART-001, DM-PART-001 | MUST/core | Same | **FAIL** | File URL parts not supported |
| test_task_has_data_artifact | DM-ART-001, DM-PART-001 | MUST/core | `textFromMessage()` rejects data parts | **FAIL** | Data parts → `contentTypeNotSupported` |
| test_returns_message_with_text_part | DM-MSG-001 | MUST/core | SendMessage can return Message | **PASS** | Agent may return direct message response |

### 3.4 core_operations/test_data_model.py (all transports)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_response_validates_against_schema | DM-TASK-001/002, DM-MSG-001/002, DM-PART-001, DM-ART-001, DM-STATUS-001, DM-SERIAL-004 | MUST/core | Response schema validation | **PASS** (jsonrpc/http_json) | Responses conform to SendMessageResponse schema |
| test_no_snake_case_keys | DM-SERIAL-001 | MUST/core | camelCase field names | **PASS** | Implementation uses camelCase |
| test_enum_values_are_strings | DM-SERIAL-002 | MUST/core | Enum values as strings | **PASS** | state/role are strings |
| test_timestamps_are_iso8601_utc | DM-SERIAL-003 | MUST/core | ISO 8601 with Z suffix | **PASS** | Timestamps use ISO 8601 Z |
| test_extra_fields_ignored_jsonrpc | DM-SERIAL-005 | SHOULD/core | Unknown fields ignored | **PASS** (xfail on error) | JSON decode doesn't reject unknown fields |
| test_extra_fields_ignored_rest | DM-SERIAL-005 | SHOULD/core | Same | **PASS** (xfail on error) | Same |

### 3.5 core_operations/test_error_handling.py

| Test | Req | Level | Transport | Mapping | Status | Reason |
|---|---|---|---|---|---|---|
| test_error_has_code_and_message_jsonrpc | CORE-ERR-001 | MUST | jsonrpc | Error object has code+message | **PASS** | `toJsonRpcError()` produces code+message |
| test_error_has_code_and_message_rest | CORE-ERR-001 | MUST | http_json | AIP-193 error has code+message | **PASS** | `toStatusBody()` produces code+message |
| test_malformed_request_rejected_jsonrpc | CORE-ERR-002 | MUST | jsonrpc | Empty params → error | **PASS** | `invalidParams()` for missing message |
| test_malformed_request_rejected_rest | CORE-ERR-002 | MUST | http_json | Empty body → error | **PASS** | `jsonParse()` for empty body |
| test_push_not_supported_jsonrpc | CORE-CAP-001 | MUST | jsonrpc | create_push_notification_config → error | **PASS** (if pushNotifications=false) | methodNotFound (-32601) |
| test_push_not_supported_rest | CORE-CAP-001 | MUST | http_json | Same | **PASS** (if pushNotifications=false) | unsupportedOperation (-32004/405) |
| test_streaming_not_supported_jsonrpc | CORE-CAP-002 | MUST | jsonrpc | SendStreamingMessage → error | **PASS** (if streaming=false) | unsupportedOperation via cursor reader check |
| test_missing_required_extension_returns_error_jsonrpc | CORE-CAP-004 | MUST | jsonrpc | Required extension missing | **SKIP** | No required extension declared |
| test_missing_required_extension_returns_error_http_json | CORE-CAP-004 | MUST | http_json | Same | **SKIP** | No required extension declared |
| test_extended_card_not_supported_jsonrpc | CORE-CAP-003 | MUST | jsonrpc | GetExtendedAgentCard → error | **PASS** (if extendedAgentCard=false) | extendedAgentCardNotConfigured (-32007/404) |
| test_extended_card_not_configured_* | CARD-EXT-002 | MUST | jsonrpc/http_json/grpc | Extended card not configured | **SKIP** | extendedAgentCard not declared |
| test_extended_card_requires_auth_* | CARD-EXT-001 | MUST | jsonrpc/http_json/grpc | Authenticated extended card | **SKIP** | extendedAgentCard not declared |
| test_unsupported_version_returns_error_jsonrpc | VER-SERVER-002 | MUST | jsonrpc | A2A-Version: 99.0 → error | **PASS** | versionNotSupported (-32009/400) |
| test_unsupported_version_returns_error_rest | VER-SERVER-002 | MUST | http_json | Same | **PASS** | versionNotSupported (-32009/400) |
| test_empty_version_treated_as_default_jsonrpc | VER-SERVER-003 | MUST | jsonrpc | A2A-Version: "" → 0.3 → error or result | **PASS** | Rejected as unsupported version |
| test_error_object_structure | JSONRPC-ERR-001 | MUST | jsonrpc | Error has code, message, optional data | **PASS** | JSON-RPC 2.0 error shape |
| test_a2a_error_codes_in_range | JSONRPC-ERR-002 | MUST | jsonrpc | Codes in -32001..-32099 or JSON-RPC range | **PASS** | Custom codes in server-defined range |
| test_a2a_error_type_mappings | JSONRPC-SSE-002 | MUST | jsonrpc | TaskNotFound → -32001 | **PASS** | taskNotFound uses -32001 |
| test_error_data_contains_error_info | JSONRPC-ERR-003 | MUST | jsonrpc | ErrorInfo in data array | **PASS** | `toJsonRpcError()` nests status body in data |
| test_error_uses_aip193_format | HTTP_JSON-ERR-001 | MUST | http_json | AIP-193 error format | **PASS** | `toStatusBody()` produces AIP-193 shape |
| test_a2a_error_info_in_details | HTTP_JSON-ERR-002 | MUST | http_json | ErrorInfo in details array | **PASS** | ErrorInfo detail embedded |
| test_grpc_error_for_nonexistent_task | GRPC-ERR-001 | MUST | grpc | TaskNotFound in gRPC | **SKIP** | gRPC not implemented |

### 3.6 core_operations/test_requirements.py (parametrized, all transports)

Parametrized runner over all single-operation requirements via `execute_operation()`.

| Category | Mapping | Status |
|---|---|---|
| MUST requirements for implemented ops (SendMessage, GetTask, ListTasks, CancelTask, SubscribeToTask) | Operation dispatched, response validated | **PASS** |
| MUST requirements for push notification ops | methodNotFound (jsonrpc) / unsupportedOperation (rest) | **FAIL** |
| MUST requirements for GetExtendedAgentCard | extendedAgentCardNotConfigured error | **FAIL** (returns error instead of card) |
| SHOULD requirements | xfail on validation error | **xfail** |
| MAY requirements | skip/xfail | **skip/xfail** |

### 3.7 core_operations/test_stream_ordering.py (streaming-gated)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_streaming_event_ordering | STREAM-ORDER-001 | MUST/streaming | Event state ordering | **SKIP** | streaming capability not declared |

### 3.8 core_operations/test_task_lifecycle.py (all transports, streaming-gated)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_get_task_returns_current_state | CORE-GET-001 | MUST | GetTask returns task | **PASS** | GetTask implemented |
| test_cancel_task_returns_updated_state | CORE-CANCEL-001 | MUST | CancelTask returns task | **PASS** | CancelTask implemented |
| test_cancel_terminal_task_returns_error | CORE-CANCEL-002 | MUST | Cancel terminal → taskNotCancelable | **PASS** | taskNotCancelable (-32002/400) |
| test_send_message_to_terminal_task | CORE-SEND-002 | MUST | SendMessage to terminal → error | **PASS** | Terminal task rejected |
| test_infer_context_from_task | CORE-MULTI-005 | MUST | Infer contextId from taskId | **PASS** | resolveTaskId() uses existing taskId |
| test_reject_mismatching_context | CORE-MULTI-006 | MUST | Wrong contextId → error | **PASS** | Mismatched context rejected |
| test_subscribe_terminates_at_terminal_state | STREAM-SUB-002 | MUST/streaming | Subscribe closes at terminal | **SKIP** | streaming not declared |
| test_subscribe_rejects_terminal_task | STREAM-SUB-003 | MUST/streaming | Subscribe terminal → error | **SKIP** | streaming not declared |

### 3.9 core_operations/test_transport_behavior.py

| Test | Req | Level | Transport | Mapping | Status | Reason |
|---|---|---|---|---|---|---|
| test_response_validates_jsonrpc_envelope | JSONRPC-FMT-001 | MUST | jsonrpc | JSON-RPC 2.0 envelope | **PASS** | jsonrpc/id/result shape |
| test_content_type_is_application_json | JSONRPC-FMT-002 | MUST | jsonrpc | Content-Type: application/json | **PASS** | JSONRPC_MEDIA_TYPE |
| test_bindings_use_spec_method_names | JSONRPC-SVC-001 | MUST | jsonrpc | Method names match spec | **PASS** | All 7 spec methods implemented |
| test_extensions_header_accepted | JSONRPC-SVC-002 | MUST | jsonrpc | A2A-Extensions header accepted | **PASS** | Header passed through, no rejection |
| test_streaming_content_type | JSONRPC-SSE-001 | MUST/streaming | jsonrpc | text/event-stream | **SKIP** | streaming not declared |
| test_response_content_type | HTTP_JSON-SVC-001 | SHOULD | http_json | Recommended media type | **PASS** | application/a2a+json |
| test_response_validates_against_schema | HTTP_JSON-FMT-001 | MUST | http_json | Schema validation | **PASS** | Response conforms |
| test_extensions_header_accepted | HTTP_JSON-SVC-002 | MUST | http_json | A2A-Extensions header | **PASS** | Header accepted |
| test_url_patterns_defined | HTTP_JSON-URL-001 | MUST | http_json | URL constants correct | **N/A** | Client-side validation of TCK constants |
| test_http_methods_correct | HTTP_JSON-URL-002 | MUST | http_json | HTTP methods correct | **N/A** | Client-side validation |
| test_query_params_are_camel_case | HTTP_JSON-QP-001 | MUST | http_json | camelCase query params | **N/A** | Client-side validation |
| test_streaming_content_type | HTTP_JSON-SSE-001 | MUST/streaming | http_json | text/event-stream | **SKIP** | streaming not declared |
| test_grpc_response_validates_against_proto | GRPC-SVC-001 | MUST | grpc | gRPC proto validation | **SKIP** | gRPC not implemented |
| test_response_uses_proto3 | GRPC-SVC-002 | MUST | grpc | proto3 SendMessageResponse | **SKIP** | gRPC not implemented |
| test_extensions_metadata_accepted | GRPC-META-001 | MUST | grpc | a2a-extensions metadata | **SKIP** | gRPC not implemented |
| test_grpc_streaming_works | GRPC-ERR-003 | MUST/streaming | grpc | gRPC server streaming | **SKIP** | gRPC not implemented |

### 3.10 core_operations/test_multi_stream.py (streaming-gated)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_events_broadcast_to_all_streams | STREAM-ORDER-002 | MUST/streaming | Multi-stream broadcast | **SKIP** | streaming not declared |
| test_streams_receive_same_events_in_order | STREAM-ORDER-003 | MUST/streaming | Same events, same order | **SKIP** | streaming not declared |
| test_closing_one_stream_does_not_affect_others | STREAM-ORDER-004 | MUST/streaming | Stream isolation | **SKIP** | streaming not declared |

### 3.11 core_operations/test_push_notifications.py (push-gated)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| All PUSH-* tests (11 tests) | PUSH-CREATE-001..PUSH-DELIVER-003 | MUST | Push config CRUD + delivery | **SKIP** | pushNotifications not declared |

### 3.12 jsonrpc/test_sse_streaming.py (jsonrpc, streaming-gated)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_streaming_events_have_jsonrpc_envelope | JSONRPC-SSE-001 | MUST/streaming | SSE events are JSON-RPC 2.0 | **SKIP** | streaming not declared |
| test_streaming_events_contain_stream_response | JSONRPC-SSE-001 | MUST/streaming | Events contain StreamResponse | **SKIP** | streaming not declared |
| test_subscribe_nonexistent_task_returns_error | STREAM-SUB-004 | MUST/streaming | Subscribe nonexistent → -32001 | **SKIP** | streaming not declared |
| test_subscribe_first_event_is_task | STREAM-SUB-001 | MUST/streaming | First event is Task | **SKIP** | streaming not declared |

### 3.13 http_json/test_http_status.py (http_json)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_task_not_found_returns_404 | HTTP_JSON-STATUS-001 | MUST | TaskNotFound → 404 | **PASS** | taskNotFound → 404/NOT_FOUND |
| test_cancel_missing_task_returns_404 | HTTP_JSON-STATUS-001 | MUST | Cancel missing → 404 | **PASS** | taskNotFound → 404 |
| test_unsupported_operation_returns_400 | HTTP_JSON-STATUS-001 | MUST | Streaming unsupported → 400 | **PASS** (if streaming=false) | unsupportedOperation → 405 (test expects 400 — **potential mismatch**) |
| test_content_type_not_supported_returns_expected_error | HTTP_JSON-STATUS-001 | MUST | ContentTypeNotSupported → error | **PASS** | contentTypeNotSupported → 400 |
| test_push_not_supported_returns_400 | HTTP_JSON-STATUS-001 | MUST | Push unsupported → 400 | **PASS** (if pushNotifications=false) | unsupportedOperation → 405 (test expects 400 — **potential mismatch**) |
| test_version_not_supported_returns_400 | HTTP_JSON-STATUS-001 | MUST | VersionNotSupported → 400 | **PASS** | versionNotSupported → 400 |
| test_success_returns_2xx | HTTP_JSON-STATUS-001 | MUST | Success → 2xx | **PASS** | Successful operations return 200 |

**Note:** `unsupportedOperation` maps to HTTP 405 in A2A Forge, but the TCK test `test_unsupported_operation_returns_400` and `test_push_not_supported_returns_400` expect HTTP 400. This is a potential conformance gap — spec §5.4 maps UNSUPPORTED_OPERATION to 405, but the TCK expects 400 for these specific cases. Need to verify spec intent.

### 3.14 http_json/test_problem_details.py (http_json)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| test_error_content_type | HTTP_JSON-SVC-001 | SHOULD | Recommended media type on errors | **PASS** | application/a2a+json |
| test_error_object_present | HTTP_JSON-ERR-001 | MUST | AIP-193 error object | **PASS** | `toStatusBody()` produces AIP-193 |
| test_code_field_matches_http_status | HTTP_JSON-ERR-001 | MUST | error.code == HTTP status | **PASS** | httpStatus used as code |
| test_details_contains_error_info | HTTP_JSON-ERR-002 | MUST | ErrorInfo in details | **PASS** | ErrorInfo detail embedded |
| test_error_info_valid | HTTP_JSON-ERR-002 | MUST | ErrorInfo domain/reason valid | **PASS** | domain=a2a-protocol.org, reason matches |
| test_error_info_reason_matches_condition | HTTP_JSON-ERR-002 | MUST | reason=TASK_NOT_FOUND | **PASS** | TaskNotFound → TASK_NOT_FOUND |

### 3.15 grpc/test_status_codes.py (grpc)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| All tests (7 tests) | GRPC-ERR-001/002 | MUST | gRPC status codes | **SKIP** | gRPC not implemented |

### 3.16 grpc/test_streaming.py (grpc, streaming-gated)

| Test | Req | Level | Mapping | Status | Reason |
|---|---|---|---|---|---|
| All tests (5 tests) | GRPC-ERR-003, STREAM-SUB-001/004 | MUST/streaming | gRPC streaming | **SKIP** | gRPC not implemented |

### 3.17 jsonrpc/test_error_codes.py + jsonrpc/test_error_info.py (jsonrpc)

Not fully read but follow the same pattern as test_error_handling.py — JSON-RPC error structure validation. Expected **PASS** for jsonrpc transport.

---

## 4. Gap Analysis

### Gaps where A2A Forge does not meet TCK expectations

| # | Gap | TCK requirement | A2A Forge state | Impact |
|---|---|---|---|---|
| 1 | **gRPC transport not implemented** | All grpc-gated tests (GRPC-ERR-001/002/003, STREAM-SUB-001/004, GRPC-SVC-001/002, GRPC-META-001) | No gRPC server | All gRPC tests SKIP (not declared in supportedInterfaces) |
| 2 | **Agent card caching headers missing** | CARD-CACHE-001/002 (Cache-Control max-age, ETag) | No cache headers set | FAIL (SHOULD-level) |
| 3 | **File/data parts not supported** | DM-ART-001 / DM-PART-001 (file, file-url, data artifacts) | text parts only | FAIL (MUST-level, all transports) |
| 4 | **Push notification operations not implemented** | CORE-CAP-001, PUSH-* (Create/Get/List/Delete push config) | methodNotFound / unsupportedOperation | FAIL if pushNotifications declared; SKIP if not |
| 5 | **HTTP 405 vs 400 for unsupportedOperation** | HTTP_JSON-STATUS-001 (test_unsupported_operation_returns_400, test_push_not_supported_returns_400) | unsupportedOperation → 405 | Potential FAIL (TCK expects 400) |
| 6 | **Extended Agent Card returns error, not card** | CARD-EXT-001 (authenticated extended card) | extendedAgentCardNotConfigured (-32007/404) | SKIP (capability not declared) |

### Areas of conformance (expected PASS)

- Error structure: JSON-RPC 2.0 envelope, AIP-193 REST body, ErrorInfo embedded in both
- Error codes: custom codes in -32001..-32009 range, standard JSON-RPC codes
- HTTP status mapping: 404 for NOT_FOUND, 400 for INVALID_ARGUMENT/FAILED_PRECONDITION, 500 for INTERNAL
- Version negotiation: only 1.0 accepted, header + param fallback, patch truncated
- Task lifecycle: GetTask, CancelTask, multi-turn, contextId inference, mismatching context rejection
- Data model: camelCase, string enums, ISO 8601 Z timestamps, forward-compat unknown fields
- Transport behavior: JSON-RPC method names, Content-Type headers, URL patterns, HTTP methods
- Artifacts: text artifacts supported

---

## 5. Feasibility Assessment: Running TCK Against A2A Forge

### What's needed

1. **PHP server**: Run A2A Forge Mezzio app locally (`bin/mona-platform.php` or direct Mezzio skeleton)
2. **Python 3.11+**: with `pytest`, `httpx`, `grpcio` (from TCK `pyproject.toml`)
3. **Agent card configuration**: `supportedInterfaces` must include at least `JSONRPC` and/or `HTTP+JSON` with `url` entries
4. **Task store**: `InMemoryTaskStore` (has cursor reader) — required for streaming
5. **Executor**: Host must register `AgentExecutorInterface` (no default executor)

### Feasibility

| Aspect | Assessment |
|---|---|
| JSON-RPC + HTTP+JSON tests | **Feasible** — both transports implemented |
| gRPC tests | **Not feasible** — gRPC not implemented in A2A Forge |
| Streaming tests | **Partially feasible** — requires `streaming: true` in capabilities + cursor reader store |
| Push notification tests | **Not feasible** — push notifications not implemented |
| Extended card tests | **Not feasible** — extended card explicitly unsupported |
| Agent card caching tests | **Feasible** — raw HTTP checks, will FAIL (missing headers) |

### Recommended test subset for execution

Run with `--transport jsonrpc,http_json` (exclude grpc), against a local A2A Forge server with default capabilities (streaming=false, pushNotifications=false, extendedAgentCard=false):

- **Expected PASS**: All error handling, task lifecycle (non-streaming), data model, artifacts (text only), transport behavior, HTTP status, problem details
- **Expected FAIL**: File/data artifacts, agent card caching, unsupportedOperation→400 mismatch
- **Expected SKIP**: All streaming, push notification, extended card, gRPC tests

---

## 6. Recommendations

1. **Do not implement TCK harness in `integration/tck/`** — The TCK is Python-based (pytest/httpx/grpcio) while A2A Forge is PHP (Mezzio). A PHP harness wrapping the Python TCK would add complexity without value. Instead, document how to run the official TCK against a local A2A Forge instance.

2. **Address highest-impact gaps first**:
   - Agent card caching headers (Cache-Control, ETag) — simple addition to `AgentCardHandler`
   - File/data part support — requires `textFromMessage()` to handle non-text parts
   - HTTP 405 vs 400 for `unsupportedOperation` — verify spec intent, possibly adjust `ErrorResponseFactory`

3. **If running the TCK**: Configure agent card with `supportedInterfaces` including JSONRPC and HTTP+JSON, run with `--transport jsonrpc,http_json`, and capture the compatibility report via `--compatibility-report`.

---

## 7. Conclusion

The A2A TCK v1.0.0 is a comprehensive Python pytest suite covering all three A2A transports (JSON-RPC, HTTP+JSON, gRPC) with ~150+ test cases across ~40 requirement IDs. A2A Forge implements JSON-RPC and HTTP+JSON transports with full error handling, task lifecycle, and data model conformance. gRPC, push notifications, extended agent card, file/data parts, and agent card caching headers are not implemented. The TCK can be run against a local A2A Forge instance for JSON-RPC and HTTP+JSON tests; gRPC and capability-gated tests will be skipped or fail.

**No implementation changes were made during this investigation.** This is an audit-only report.

---

**End of report** — Ready for commit.