# A2A Forge — A2A v1.0 Conformance Audit

This directory contains the internal A2A v1.0 protocol conformance audit for A2A Forge.

These documents record the project's conformance progress against the official
[A2A Protocol v1.0 TCK](https://github.com/a2aproject/a2a-tck). They are
internal engineering records, not user-facing SDK documentation.

## Purpose

- Track which A2A v1.0 MUST/SHOULD/MAY requirements Forge satisfies.
- Record TCK execution results, failure analysis, and remediation status.
- Preserve historical evidence of conformance improvements over time.

## Directory structure

| Path | Contents |
|------|----------|
| `protocol/` | Protocol requirements and coverage matrix |
| `tck/` | TCK conformance results, MUST matrix, failure analysis, remediation plan |
| `tck/history/` | Historical audit reports (Phase 19–25, superseded) |
| `tck/evidence/` | Raw TCK execution evidence (Phase 26) |
| `streaming/` | Streaming semantics investigation |

## Conformance status

This repository is **not** claiming complete A2A v1.0 MUST conformance.
See `tck/AUDIT-TCK-MUST-MATRIX.md` for the authoritative, requirement-level
status (35 PASS / 19 FAIL / 38 SKIPPED / 7 MANUAL / 16 NOT TESTED at the
Phase 26 baseline).

## Related user-facing documentation

User-facing SDK documentation lives in `docs/` and `site/`. Conformance audit
documents are not included in the public SDK documentation navigation.
