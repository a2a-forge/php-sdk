# AUDIT — Streaming Semantics (STREAM-ORDER-001)

**Scope:** Streaming (`SubscribeToTask` / SSE) semantics on the Forge Mezzio server.
**Related:** `../tck/history/AUDIT-STREAMING-INTEROPERABILITY.md` (transport/interoperability notes), `../tck/AUDIT-TCK-FAILURE-ANALYSIS.md` §17, `../tck/AUDIT-TCK-MUST-MATRIX.md`.
**Phase:** 26 (fresh baseline). **Status:** Classification complete; deep diagnostics IN PROGRESS — underlying server-stall limitation identified and retained, per-stream event semantics not yet fully characterized. Investigative only; no production code modified.

---

## 1. Summary

- `STREAM-ORDER-001` is a **MUST-level** requirement that **fails on BOTH transports** (JSON-RPC and HTTP+JSON) in the fresh Phase 26 baseline.
- It is classified as a **streaming event semantics** defect (ordering / `statusUpdate` shape), distinct from the unary response-envelope defect (RC-13) and the push-notification error-mapping defect (RC-8).
- A **harness-level limitation** is present and retained: the PHP built-in server (`integration/two-agent/server/router.php`, single-threaded) can block under active `LazySseStream` streams, which suppresses some streaming observations. Server-stability measures from Phase 23 (`ignore_user_abort`, `@flush()`, try/catch, `stream_max_lifetime_seconds=10`) are retained but do not fully eliminate the single-thread block.
- Deep diagnostics of per-stream event ordering and `statusUpdate` shape were **not completed** in Phase 26; this document records the confirmed state and the diagnostic plan.

## 2. What is confirmed

| Item | Value |
|---|---|
| Failing requirement | `STREAM-ORDER-001` (MUST) |
| Transports | jsonrpc AND http_json (both) |
| Classification | Streaming semantics (ordering / `statusUpdate` shape), not unary envelope |
| Distinct from | RC-13 (HTTP+JSON flat envelope, unary), RC-8 (push error codes) |
| Harness limitation | PHP built-in server single-thread block under active SSE streams (retained, Phase 23 measures) |

## 3. Why this is separate from the unary defects

- **RC-13** concerns the *unary* `message:send`/`getTask` response envelope (flat vs `{"task":…}`/`{"message":…}`) and only affects httpjson.
- **RC-8** concerns push-notification *error* codes/status (`-32601`/`405` vs `-32003`/`400`).
- **STREAM-ORDER-001** concerns the *streamed* sequence/shape of events (e.g., the order and shape of `statusUpdate` events and their relationship to the final state). It is a streaming-protocol concern, not a single-response JSON envelope concern, and it appears on jsonrpc too, so it is not an HTTP+JSON-only envelope artifact.

## 4. Current hypothesis (to be validated by diagnostics)

1. **Event ordering:** Forge may emit streamed events in a sequence that does not match the spec's required order (e.g., a terminal state/`completed` before the final `statusUpdate`, or state transitions not monotonically ordered), or the test expects a specific ordering that the current implementation does not guarantee under the harness's single-threaded stream handling.
2. **`statusUpdate` shape:** The streamed `statusUpdate` event payload/shape may not match what the TCK expects (field presence/nesting), possibly interacting with the same flat-vs-wrapped serialization used elsewhere (but note: jsonrpc also fails, so the cause is broader than the httpjson envelope alone).
3. **Harness stall interaction:** The single-thread built-in server may truncate/reorder a stream when the client disconnects or when the stream lifetime is bounded (`stream_max_lifetime_seconds=10`), which can produce ordering/shape failures that are partly harness artifacts.

These are **hypotheses pending diagnostics**, not confirmed root causes.

## 5. Diagnostic plan (next)

1. Capture a failing `STREAM-ORDER-001` run per transport with full streamed-event log (both directions, timestamps, event types, payloads).
2. Instrument the SSE/stream emission path to log the ordered event sequence and compare against the spec's required ordering and the TCK's expectation.
3. Separate harness artifacts from real defects: rerun with a stream lifetime/large enough to observe the full sequence; check whether the single-thread server truncates mid-stream.
4. If a real ordering/shape defect is confirmed, classify as a Forge streaming fix (targeted, not a broad refactor); if harness-only, document and adjust the harness/stream bounds.
5. Re-run `STREAM-ORDER-001` per transport and update this audit + the MUST matrix.

## 6. Constraints / non-goals

- No production code changes in Phase 26 (investigative).
- No TCK modifications.
- Stream lifetime / single-thread harness behavior: retained for stability; any change must be documented as harness configuration, not protocol (consistent with Phase 23).
- Do not conflate streaming ordering with the unary envelope (RC-13) or push errors (RC-8).

## 7. Open questions

- Is `STREAM-ORDER-001` a pure ordering assertion, a `statusUpdate` shape assertion, or both?
- Does the single-thread server stall affect the observed ordering, or is the ordering genuinely wrong?
- Does the `statusUpdate` shape failure share a serialization root with RC-13 even though jsonrpc also fails (e.g., a shared factory)?
- What is the minimal, spec-conformant event sequence the TCK requires?

---

*Status: classification + summary complete; diagnostics per §5 pending. Update MUST matrix / TCK results once §5 completes.*
