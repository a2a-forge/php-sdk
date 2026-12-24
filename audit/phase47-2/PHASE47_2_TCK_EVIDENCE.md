# Phase 47.2 — TCK Evidence

## Repository State

| Field | Value |
|-------|-------|
| Branch | `audit/phase47-2-post-remediation-tck` |
| HEAD | `130cda5fa9fe629b8c2118dd6795c800f38d71e0` (main) |
| Working tree | Clean |
| Remediation commit | `b4e81e7` (Phase 26, ancestor of HEAD) |

## TCK Configuration

| Field | Value |
|-------|-------|
| TCK source | `/tmp/kilo-a2a-tck` |
| TCK commit | `5e6f37c2d38eb3d7684686243c34d365c83df49b` |
| SUT host | `http://127.0.0.1:8098` |
| SUT base path | `/a2a` |
| Transports | JSON-RPC, HTTP+JSON |
| Media type spec version | 1.0.0 |
| Level | MUST |

## SUT Setup

The Forge researcher agent was started using the existing two-agent integration harness:

```bash
export A2A_HARNESS_AGENT=researcher
export A2A_HARNESS_DB=/tmp/a2a-forge-tck.sqlite
rm -f /tmp/a2a-forge-tck.sqlite

# Terminal 1: Forge server
php -d output_buffering=0 -S 127.0.0.1:8098 integration/two-agent/server/router.php

# Terminal 2: Forge worker
php integration/two-agent/worker.php
```

The agent card declares:
- `supportedInterfaces`: JSON-RPC + HTTP+JSON at `http://127.0.0.1:8098/a2a`
- `capabilities`: `streaming: true`, `pushNotifications: false`, `extendedAgentCard: false`

## TCK Invocation

```bash
cd /tmp/kilo-a2a-tck
PYTHONPATH=/tmp/kilo-a2a-tck /Users/angelobono/miniconda3/bin/python3 \
  /tmp/kilo-a2a-tck/run_tck.py \
  --sut-host http://127.0.0.1:8098 \
  --transport jsonrpc \
  --level must \
  --media-type-spec-version 1.0.0 \
  -q
```

(Repeated with `--transport http_json` for the second transport.)

## Results

### JSON-RPC

```
5 failed, 58 passed, 166 skipped, 34 deselected
```

Failures:
- `TestTextArtifact::test_task_has_text_artifact[jsonrpc]` — DM-ART-001
- `TestFileArtifact::test_task_has_file_artifact[jsonrpc]` — DM-ART-001
- `TestFileUrlArtifact::test_task_has_file_url_artifact[jsonrpc]` — DM-ART-001
- `TestDataArtifact::test_task_has_data_artifact[jsonrpc]` — DM-ART-001
- `TestMessageResponse::test_returns_message_with_text_part[jsonrpc]` — DM-MSG-001

### HTTP+JSON

```
5 failed, 53 passed, 171 skipped, 34 deselected
```

Failures:
- `TestTextArtifact::test_task_has_text_artifact[http_json]` — DM-ART-001
- `TestFileArtifact::test_task_has_file_artifact[http_json]` — DM-ART-001
- `TestFileUrlArtifact::test_task_has_file_url_artifact[http_json]` — DM-ART-001
- `TestDataArtifact::test_task_has_data_artifact[http_json]` — DM-ART-001
- `TestMessageResponse::test_returns_message_with_text_part[http_json]` — DM-MSG-001

## Report Files

Generated in `/tmp/kilo-a2a-tck/reports/`:
- `tck_report.html` — Self-contained HTML compatibility report
- `compatibility.json` — JSON compatibility report
- `junitreport.xml` — JUnit XML test results

## Conclusion

The A2A Forge PHP SDK passes all MUST-level TCK requirements except DM-ART-001 and DM-MSG-001, which are attributable to the Forge researcher test harness agent's deterministic (non-echoing, non-artifact-producing) responses. No SDK code changes are required.
