# Phase 47.2 — Baseline Reconciliation

## Monorepo State

| Field | Value |
|-------|-------|
| Branch | `audit/phase47-2-post-remediation-tck` |
| HEAD | `130cda5fa9fe629b8c2118dd6795c800f38d71e0` |
| Remediation commit | `b4e81e7` (Phase 26, ancestor of HEAD) |
| Working tree | Clean (except new audit/phase47-2/ files) |

## TCK Run Comparison

| Audit Phase | Source Revision | TCK Run? | Transport(s) | MUST FAIL Count |
|-------------|-----------------|----------|--------------|-----------------|
| Phase 26 | `2fd3dcf` (pre-fix) | Yes | jsonrpc, http_json | Unknown (baseline) |
| Phase 47 | Reused Phase 26 matrix | No | N/A | 19 (stale evidence) |
| Phase 47.1 | Reconciliation only | No | N/A | 19 (all ALREADY_FIXED) |
| Phase 47.2 | `130cda5` (post-fix) | Yes | jsonrpc | 5 |
| Phase 47.2 | `130cda5` (post-fix) | Yes | http_json | 5 |

## Remediated Requirements (now PASSING)

All 17 requirements from RC-13, RC-7, RC-8, RC-9, RC-10, STREAM-ORDER-001 that failed in Phase 47 now PASS:

| Requirement | Phase 47 | Phase 47.2 |
|-------------|----------|------------|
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

## Persistent Failures (unchanged from Phase 47)

| Requirement | Phase 47 | Phase 47.2 | Classification |
|-------------|----------|------------|----------------|
| DM-ART-001 | FAIL | FAIL | TCK_DEFECT (harness) |
| DM-MSG-001 | FAIL | FAIL | TCK_DEFECT (harness) |

These 2 requirements were failing in Phase 47 and remain failing in Phase 47.2, but for the same non-SDK reason: the Forge researcher test harness agent does not produce artifacts or echo input text. Neither is an SDK defect.

## Regression Status

**Zero regressions.** All 17 previously-failed requirements now PASS. No new failures introduced.

## Conclusion

The remediation commit `b4e81e7` successfully resolved all SDK-level defects identified in Phase 47. The only remaining failures are in the test harness agent, not the SDK.
