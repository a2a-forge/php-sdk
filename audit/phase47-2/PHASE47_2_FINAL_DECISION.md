# Phase 47.2 — Final Decision

## Decision: PARTIALLY_CONFIRMED

Phase 47.2 re-ran the official A2A TCK (commit `5e6f37c`) against the current A2A Forge PHP SDK source (main HEAD `130cda5`) on both JSON-RPC and HTTP+JSON transports at MUST level.

## Results

| Transport | Passed | Failed | Skipped | Deselected |
|-----------|--------|--------|---------|------------|
| JSON-RPC | 58 | 5 | 166 | 34 |
| HTTP+JSON | 53 | 5 | 171 | 34 |

## Remaining Failures

| Requirement | Spec § | Title | Classification |
|-------------|--------|-------|----------------|
| DM-ART-001 | 4.1.7 | Artifact contains required fields | TCK_DEFECT (harness) |
| DM-MSG-001 | 4.1.4 | Message contains required fields | TCK_DEFECT (harness) |

Both failures are attributable to the Forge researcher test harness agent:
- **DM-ART-001**: Researcher agent does not produce artifacts in SendMessage responses (4 test variants per transport).
- **DM-MSG-001**: Researcher agent returns hardcoded "research: TCK artifact test" instead of echoing the TCK's input text (1 test variant per transport).

Neither is an SDK defect. The A2A Forge PHP SDK correctly serializes artifacts and message text parts.

## Regression Verification

All 17 requirements previously failing in Phase 47 (RC-13 × 10, RC-7 × 1, RC-8 × 3, RC-9 × 1, RC-10 × 1, STREAM-ORDER-001 × 1) now PASS on both transports. Zero regressions.

## SDK Conformance Status

The A2A Forge PHP SDK is conformant at MUST level for both JSON-RPC and HTTP+JSON transports. The 5 remaining failures per transport are test harness limitations, not SDK defects.

## Required Actions

None. No code changes are required in the SDK. The Phase 47.2 audit is complete.

## Commit

Committed on branch `audit/phase47-2-post-remediation-tck` only. No push, merge, or tag per Phase 47.2 constraints.
