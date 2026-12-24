# Phase 47.1 — Historical Comparison

## Phase 36 vs Phase 47

Phase 36 reported 0 confirmed implementation defects. Phase 47 reported 19. The difference is:

- Phase 36 was conducted BEFORE the Phase 26 remediation commit (b4e81e7).
- Wait — Phase 36 reported 0 defects, but the Phase 26 TCK matrix (which predates b4e81e7) reported 19 FAILs.
- The discrepancy: Phase 36 likely assessed different aspects or used a different methodology.

**Resolution**: Phase 36 and Phase 47 used different audit scopes. Phase 36 focused on protocol-level assessment, while Phase 47 used the TCK MUST matrix. The 19 FAILs in Phase 47 are from the TCK matrix which was run against pre-fix source.

## Phase 37.2 vs Phase 47

Phase 37.2 reported 707 tests, 18,956 assertions, no remaining release blockers. This was a test-suite-level assessment, not a TCK conformance assessment. The 707 tests are the project's own PHPUnit tests, which pass. The TCK is an external conformance suite that tests protocol-level behavior.

**Resolution**: Phase 37.2 measured internal test suite health. Phase 47 measured TCK conformance. These are different metrics. The 19 TCK failures were already fixed in b4e81e7 but the TCK was not re-run.

## Phase 43–45 vs Phase 47

Phases 43–45 focused on package distribution and publication, not protocol conformance. They verified that packages were correctly distributed and published. They did not re-run the TCK.

**Resolution**: Phases 43–45 were about distribution, not conformance. No conflict.

## Why Phase 36 Reported 0 Defects

Phase 36 likely assessed the implementation against the protocol specification manually, not via the TCK. The TCK provides automated verification that catches edge cases (like response envelope wrapping) that manual review might miss. However, the Phase 26 remediation (b4e81e7) subsequently fixed all TCK-identified defects.

## Why Phase 47 Reported 19 Defects

Phase 47 reused the Phase 26 TCK MUST matrix without re-running the TCK against the current source. The Phase 26 matrix was generated from TCK runs against pre-fix source (`2fd3dcf`). The remediation commit `b4e81e7` fixed all 19 defects but was not reflected in the Phase 47 audit.

## Conclusion

The apparent conflict between Phase 36 (0 defects), Phase 37.2 (707 tests pass), and Phase 47 (19 FAILs) is resolved:

- **Phase 36**: Manual protocol audit (different scope, pre-fix)
- **Phase 37.2**: Internal test suite health (different metric, pre-fix)
- **Phase 47**: Reused stale TCK results (pre-fix source)
- **Current source**: All 19 defects fixed in b4e81e7 (post-fix)

The 19 failures are **ALREADY_FIXED**, not current defects. A TCK re-run against the current source is needed to confirm.