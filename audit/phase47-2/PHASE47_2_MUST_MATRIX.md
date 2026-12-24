# Phase 47.2 — MUST Requirement Matrix

## Source

TCK: `a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b`
SUT: A2A Forge Mezzio server, `http://127.0.0.1:8098`, base path `/a2a`
Source: monorepo main HEAD `130cda5` (includes remediation commit `b4e81e7`)
Transports tested: JSON-RPC, HTTP+JSON
Level: MUST only

## Status Distribution (per transport)

### JSON-RPC

| Status | Count | Percentage |
|--------|-------|------------|
| PASS | 58 | 22.4% |
| FAIL | 5 | 1.9% |
| SKIPPED | 166 | 64.1% |
| NOT TESTED | 34 | 13.1% |
| **Total** | **259** | **100%** |

### HTTP+JSON

| Status | Count | Percentage |
|--------|-------|------------|
| PASS | 53 | 20.5% |
| FAIL | 5 | 1.9% |
| SKIPPED | 171 | 66.0% |
| NOT TESTED | 34 | 13.1% |
| **Total** | **259** | **100%** |

## Failing Requirements (5 per transport)

### DM-ART-001 [Artifact contains required fields] — Spec §4.1.7

| Test | Transport | Error |
|------|-----------|-------|
| TestTextArtifact::test_task_has_text_artifact | jsonrpc | Response contains no artifacts |
| TestTextArtifact::test_task_has_text_artifact | http_json | Response contains no artifacts |
| TestFileArtifact::test_task_has_file_artifact | jsonrpc | Response contains no artifacts |
| TestFileArtifact::test_task_has_file_artifact | http_json | Response contains no artifacts |
| TestFileUrlArtifact::test_task_has_file_url_artifact | jsonrpc | Response contains no artifacts |
| TestFileUrlArtifact::test_task_has_file_url_artifact | http_json | Response contains no artifacts |
| TestDataArtifact::test_task_has_data_artifact | jsonrpc | Response contains no artifacts |
| TestDataArtifact::test_task_has_data_artifact | http_json | Response contains no artifacts |

**Root cause**: The Forge researcher agent's SendMessage handler does not include artifacts in its response. This is a test harness agent limitation, not an SDK defect. The SDK correctly serializes artifacts when present.

### DM-MSG-001 [Message contains required fields] — Spec §4.1.4

| Test | Transport | Error |
|------|-----------|-------|
| TestMessageResponse::test_returns_message_with_text_part | jsonrpc | Expected text 'Direct message response', got 'research: TCK artifact test' |
| TestMessageResponse::test_returns_message_with_text_part | http_json | Expected text 'Direct message response', got 'research: TCK artifact test' |

**Root cause**: The Forge researcher agent returns hardcoded text "research: TCK artifact test" instead of the TCK's expected echo "Direct message response". This is a test harness agent limitation, not an SDK defect.

## Previously Failed Requirements Now PASSING

All 17 requirements from Phase 47 classes RC-13, RC-7, RC-8, RC-9, RC-10, STREAM-ORDER-001 now PASS on both transports:

| Requirement | Phase 47 Status | Phase 47.2 Status |
|-------------|-----------------|-------------------|
| CORE-EXECUTION-MODE-001 | FAIL | PASS |
| CORE-EXECUTION-MODE-002 | FAIL | PASS |
| CORE-SEND-001 | FAIL | PASS |
| DM-MSG-002 | FAIL | PASS |
| DM-PART-001 | FAIL | PASS |
| DM-SERIAL-004 | FAIL | PASS |
| DM-STATUS-001 | FAIL | PASS |
| DM-TASK-001 | FAIL | PASS |
| DM-TASK-002 | FAIL | PASS |
| HTTP_JSON-FMT-001 | FAIL | PASS |
| CORE-MULTI-004 | FAIL | PASS |
| CORE-CAP-001 | FAIL | PASS |
| JSONRPC-SSE-002 | FAIL | PASS |
| HTTP_JSON-STATUS-001 | FAIL | PASS |
| CORE-CAP-003 | FAIL | PASS |
| STREAM-SUB-004 | FAIL | PASS |
| STREAM-ORDER-001 | FAIL | PASS |

**Zero regressions.**
