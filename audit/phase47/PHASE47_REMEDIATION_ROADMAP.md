# Phase 47 — Remediation Roadmap

## Priority 1: License Migration (BLOCKER for community listing)

**Action**: Migrate LICENSE from MIT to Apache-2.0.
**Files**: `LICENSE`, `packages/*/LICENSE` (distributed), `docs/` references
**Impact**: Required for A2A community listing. No code changes.
**Effort**: Low (file replacement + copyright notice update)

## Priority 2: RC-13 HTTP+JSON Envelope Fix (10 MUST failures)

**Action**: Wrap HTTP+JSON responses in `{"task": {...}}` / `{"message": {...}}` envelopes.
**Files**: `packages/mezzio/src/Handler/RestHandler.php`
**Impact**: Fixes 10 MUST failures on HTTP+JSON transport.
**Effort**: Medium — REST handler response serialization.

## Priority 3: RC-7 Unknown TaskId (1 MUST failure, both transports)

**Action**: Return `TaskNotFoundError` for unknown taskId instead of creating new task.
**Files**: `packages/mezzio/src/Handler/JsonRpcHandler.php`, `RestHandler.php`
**Impact**: Fixes CORE-MULTI-004 on both transports.
**Effort**: Low.

## Priority 4: RC-8 Push Notification Error Mapping (3 MUST failures, both transports)

**Action**: Change `pushNotificationNotSupported()` to use AIP-193 status code instead of HTTP 400.
**Files**: `packages/mezzio/src/ErrorResponseFactory.php`
**Impact**: Fixes CORE-CAP-001, JSONRPC-SSE-002, HTTP_JSON-STATUS-001.
**Effort**: Low.

## Priority 5: RC-9 Extended Agent Card Error (1 MUST failure, jsonrpc only)

**Action**: Return -32004 instead of -32007 for extended agent card not configured.
**Files**: `packages/mezzio/src/ErrorResponseFactory.php`
**Impact**: Fixes CORE-CAP-003.
**Effort**: Low.

## Priority 6: RC-10 SubscribeToTask Nonexistent Task (1 MUST failure, httpjson only)

**Action**: Validate task existence before subscribing; return 404 TaskNotFoundError.
**Files**: `packages/mezzio/src/Handler/RestHandler.php`
**Impact**: Fixes STREAM-SUB-004.
**Effort**: Low.

## Priority 7: STREAM-ORDER-001 Streaming Ordering (1 MUST failure, both transports)

**Action**: Investigate and fix event ordering/shape in streaming.
**Files**: `packages/mezzio/src/Stream/`, `TaskStreamingService`
**Impact**: Fixes STREAM-ORDER-001.
**Effort**: Medium — requires streaming semantics investigation.

## Priority 8: DM-ART-001 and DM-MSG-001 (2 MUST failures, mixed causes)

**Action**: Fix RC-13 envelope (part of Priority 2) + verify TCK test harness text echo.
**Note**: DM-MSG-001 may require TCK-side fix (text echo mismatch). RC-13 fix may resolve DM-MSG-002, DM-PART-001, etc.
**Effort**: Medium.

## Priority 9: Authentication Integration Documentation

**Action**: Document how host authentication middleware integrates with A2A Forge handlers.
**Files**: `docs/` (new guide or section)
**Impact**: Clarifies the delegation model for users.
**Effort**: Low.

## Priority 10: Community Listing Submission

**Action**: After all blockers resolved, open issue on a2aproject/A2A for community SDK listing.
**Prerequisites**: Apache-2.0 license, all MUST failures resolved, documentation complete.
**Effort**: Low (administrative).

## Package Responsibility Summary

| Package | Remediation Scope |
|---|---|
| a2a-forge/core | No changes needed (protocol types, AgentCardData already supports security schemes) |
| a2a-forge/client-http | No changes needed |
| a2a-forge/client | No changes needed |
| a2a-forge/storage-sqlite | No changes needed |
| a2a-forge/mezzio | RC-13 envelope, RC-7, RC-8, RC-9, RC-10, STREAM-ORDER-001 — all Mezzio handler fixes |

All remediation is concentrated in the Mezzio package (handlers and error factory). Core remains framework-independent.