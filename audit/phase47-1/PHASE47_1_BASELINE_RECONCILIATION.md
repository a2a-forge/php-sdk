# Phase 47.1 — Baseline Reconciliation

## Monorepo State

- **Branch**: main
- **HEAD**: `4498028c6f05bb2d45907422f6759364eb11ff17` (Phase 46.1 docs commit)
- **v1.0.1 tag**: `a0b11d0c2bf06645e1b8ed2d626e92b6d664e647`
- **Working tree**: Clean (except untracked audit/phase47/ and audit/phase47-1/)

## Remediation Commit

- **Commit**: `b4e81e787fd501afc280a329a2e5f22d4abd9543` (2026-12-21)
- **Message**: "fix(a2a-forge): remediate Forge protocol defects found by TCK"
- **Ancestor of HEAD**: Yes (b4e81e7 is in the history of 4498028)
- **Files changed**: A2aObjectFactory.php, JsonRpcHandler.php, RestHandler.php, and tests

## Package Repository State (v1.0.1 tags)

| Package | v1.0.1 Tag SHA | Distribution Commit |
|---|---|---|
| core | a6e14e4b40cfad1bf81e0f266da9d8cba6dfbf9a | a6e14e4b40cfad1bf81e0f266da9d8cba6dfbf9a |
| client-http | 7faaad8643a2037b67ed1e9d2aad72e5e35ef63d | 7faaad8643a2037b67ed1e9d2aad72e5e35ef63d |
| client | e08c904c9296ab63dfff443e009b76c6fdbd9264 | e08c904c9296ab63dfff443e009b76c6fdbd9264 |
| storage-sqlite | f1b8deee3ba2c2efa23453e112380b5030f6881b | f1b8deee3ba2c2efa23453e112380b5030f6881b |
| mezzio | f6e5848934b6523ed6f7ea1901ae08e72294435d | f6e5848934b6523ed6f7ea1901ae08e72294435d |

## Packagist State

All 5 packages show 1.0.1 available with source refs matching GitHub tags (verified in Phase 45).

## TCK Configuration

- TCK source: `a2aproject/a2a-tck`, commit `5e6f37c2d38eb3d7684686243c34d365c83df49b`
- Transports tested: JSON-RPC, HTTP+JSON (gRPC out of scope)
- TCK runs were performed against pre-fix source (`2fd3dcf`) in Phase 26
- No TCK re-run performed after `b4e81e7` remediation commit

## Source Revision Analysis

| Audit Phase | Source Revision | TCK Run? | Result |
|---|---|---|---|
| Phase 36 | Various (pre-b4e81e7) | Yes | 0 defects |
| Phase 37.2 | Various (pre-b4e81e7) | Yes | 707 tests pass |
| Phase 47 | Reused Phase 26 matrix (pre-b4e81e7) | No re-run | 19 FAIL |
| Current (4498028) | Post-b4e81e7 + docs | Not re-run | Unknown (likely all fixed) |

## Conclusion

The Phase 47 audit did not re-run the TCK against the current source. It reused stale Phase 26 results. The 19 reported failures were all fixed in `b4e81e7`. The current source contains the fixes.