# A2A Forge — TCK Conformance Audit

This directory contains TCK (Technology Compatibility Kit) conformance audit
documents for A2A Forge against the official A2A Protocol v1.0 TCK.

## TCK version

- Repository: `https://github.com/a2aproject/a2a-tck`
- Commit: `5e6f37c2d38eb3d7684686243c34d365c83df49b` (v1.0.0)
- Transports in scope: JSON-RPC and HTTP+JSON (gRPC out of scope)
- Media-type spec version: 1.0.0

## How to reproduce

TCK runs are executed against a local Forge Mezzio server on `127.0.0.1:8098`
using the two-agent integration harness. The TCK is invoked via pytest directly
(on Python 3.13.5, bypassing the `pyproject.toml` `requires-python >=3.15`
constraint):

```bash
cd /tmp/kilo-a2a-tck
PYTHONPATH=/tmp/kilo-a2a-tck pytest tests/compatibility/ \
  --transport jsonrpc,http_json \
  --media-type-spec-version 1.0.0 \
  --level must
```

The Forge server must be running and reachable at `http://127.0.0.1:8098/a2a`.

## Current results

Authoritative Phase 26 baseline (Forge `origin/main` @ `2fd3dcf`, two runs per
transport, identical results):

| Transport | Passed | Failed | Skipped | Errors |
|-----------|--------|--------|---------|--------|
| JSON-RPC  | 57     | 13     | 193     | 0      |
| HTTP+JSON | 48     | 18     | 197     | 0      |

MUST-level (`--level must`, 229 selected):

| Transport | Failed | Passed | Skipped | Deselected |
|-----------|--------|--------|---------|------------|
| JSON-RPC  | 10     | 53     | 166     | 34         |
| HTTP+JSON | 15     | 43     | 171     | 34         |

## Status interpretation

| Status | Meaning |
|--------|---------|
| `PASS` | Requirement verified successfully by the TCK on the reported transport(s). |
| `FAIL` | Requirement was tested and did not conform. |
| `SKIPPED` | Automated test skipped (transport filter, capability gate, or fixture precondition). Never a pass. |
| `MANUAL` | Verification requires manual assessment (TLS, signing, client-side behavior). |
| `NOT TESTED` | No sufficient automated verification exists (0 TCK tests for the requirement). |

## Documents

| Document | Purpose |
|----------|---------|
| `AUDIT-TCK-RESULTS.md` | Current Phase 26 TCK conformance results and baseline |
| `AUDIT-TCK-MUST-MATRIX.md` | Authoritative 115-requirement MUST conformance matrix |
| `AUDIT-TCK-FAILURE-ANALYSIS.md` | Failure analysis and root-cause classification |
| `AUDIT-TCK-REMEDIATION-PLAN.md` | Remediation backlog and priority roadmap |

## Evidence

Raw TCK execution artifacts are preserved in `evidence/phase26/` (two runs per
transport: logs, JUnit XML, compatibility JSON, HTML reports).

Historical results (Phase 19–25) are preserved in `history/` and are clearly
labeled as superseded baselines. They must not be mistaken for current
conformance status.

## What is NOT in this directory

- No `compatibility.json` stale machine-readable report that could be mistaken
  for current results.
- No claim of complete A2A v1.0 MUST conformance.
- No SKIPPED, MANUAL, or NOT TESTED requirements presented as PASS.
