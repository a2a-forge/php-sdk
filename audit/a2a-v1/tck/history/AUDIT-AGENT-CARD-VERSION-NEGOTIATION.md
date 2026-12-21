# A2A Forge — Agent Card Discovery & Version Negotiation Audit

**Phase 19.1** — Resolve the A2A v1.0 Agent Card discovery / `A2A-Version` header incompatibility that blocked Phase 19.
**Status:** Investigation complete — no production code changed. Recommendation documented.
**Baseline:** Branch `main`, HEAD `bf8fa4f` (Phase 19), working tree clean.

---

## 1. Exact specification revision and relevant sections

- Specification: A2A Protocol v1.0.0 (pinned TCK revision `5e6f37c` at `/tmp/kilo-a2a-tck/specification/specification.md`)
- Relevant sections:

| Section | Topic | Relevance |
|---|---|---|
| §3.2.6 | Service Parameters | `A2A-Version` is an A2A service parameter; transmitted via HTTP headers for HTTP bindings |
| §3.6 | Versioning | Version identified via `Major.Minor`; patch versions ignored |
| §3.6.1 | Client Responsibilities | "Clients MUST send the `A2A-Version` header with each request... (except for 0.3 Clients - 0.3 will be assumed for empty header)" |
| §3.6.2 | Server Responsibilities | "Agents MUST interpret empty value as 0.3 version... If the version is not supported by the interface, agents MUST return a VersionNotSupportedError" |
| §8.1 | Agent Card purpose | Servers MUST make an Agent Card available; clients use it "for discovering suitable agents and configuring interactions" |
| §8.2 | Discovery mechanisms | Well-known URI `/.well-known/agent-card.json`; Registries/Catalogs; Direct Configuration |
| §8.6 | Agent Card caching | SHOULD use Cache-Control, ETag, Last-Modified |
| §8.6 | Discovery example (line 1826) | `GET /.well-known/agent-card.json HTTP/1.1` — **no A2A-Version header** |
| §14.2.1 | A2A-Version header registration | Header indicates protocol version; if unsupported, agent returns VersionNotSupportedError |
| §14.3 | Well-known URI registration | `.well-known/agent-card.json` MUST return an AgentCard object |

---

## 2. Normative analysis

### Question 1 — Does "each request" in §3.6.1 necessarily include the initial well-known Agent Card request?

**Not clearly.** §3.6.1 states: "Clients MUST send the `A2A-Version` header with each request to maintain compatibility after an agent upgrades to a new version of the protocol (except for 0.3 Clients - 0.3 will be assumed for empty header)."

The parenthetical exception is decisive: it explicitly contemplates an **empty header** as a valid client state ("0.3 will be assumed for empty header"). If discovery requests were categorically required to carry `A2A-Version`, there would be no need to carve out the empty-header/0.3 case — clients would simply always send 1.0. The existence of the 0.3 exception implies the spec anticipates clients (including discovery clients) arriving without a version.

### Question 2 — Is the Agent Card discovery endpoint itself an A2A protocol operation, or a discovery resource preceding protocol interaction?

It is a **discovery resource preceding protocol interaction**. §8.1: "A2A Servers MUST make an Agent Card available... Clients use this information for discovering suitable agents and **configuring interactions**." The card tells the client what transports, versions, and capabilities the server supports — information the client needs **before** it can form a valid protocol operation (including before it knows which `A2A-Version` to send). Discovery logically precedes negotiation: a client cannot know the server's supported version until it reads the card.

### Question 3 — Does §3.6.2's requirement to interpret empty version as 0.3 apply to the Agent Card discovery request?

**Ambiguous.** §3.6.2 states: "Agents MUST interpret empty value as 0.3 version... If the version is not supported by the interface, agents MUST return a VersionNotSupportedError." Read literally, this applies to ALL HTTP requests including discovery: empty → 0.3 → Forge only supports 1.0 → VersionNotSupportedError (400). That is exactly Forge's current behavior, which is spec-compliant under this reading.

However, read together with §8.2's discovery example (which fetches without `A2A-Version` expecting success), a literal reading of §3.6.2 would make the spec's own discovery example non-functional. This is a genuine internal tension.

### Question 4 — Is a client expected to know which protocol version to request before retrieving the Agent Card?

**No.** §8.1 and §8.2 position the Agent Card as the mechanism by which the client learns the server's capabilities, including which protocol versions/interfaces are supported (`supportedInterfaces` with `protocolBinding` and `protocolVersion` per AgentInterface, §8.3). Requiring the client to already know `A2A-Version: 1.0` before fetching the card creates a chicken-and-egg problem: the client needs the card to know what version to use, but needs to send a version to get the card.

### Question 5 — Does the specification explicitly require version negotiation on the Agent Card endpoint?

**No.** No section explicitly states that `/.well-known/agent-card.json` is subject to `A2A-Version` negotiation. §3.6.1 says "each request" but immediately excepts empty headers (0.3 assumed). §8.2 describes discovery as a pre-interaction step. The only explicit version-negotiation requirements (§3.6.1/§3.6.2) are framed around protocol operations (Get Task, Send Message, etc.), not the well-known discovery URI.

### Question 6 — Is there any normative text that exempts discovery from version negotiation?

**No explicit exemption exists.** But §8.2's worked example (line 1826: `GET /.well-known/agent-card.json HTTP/1.1` with no `A2A-Version`, expecting a 200 AgentCard response) functions as a **normative example** of discovery behavior. Combined with §3.6.1's empty-header exception and §8.1's "discovery precedes interaction" framing, the spec's own example implies discovery should succeed without the header.

### Reasoned conclusion

There is a **genuine, unresolvable tension** in the v1.0 spec:

| Reading | Forge behavior | TCK fixture behavior | Spec basis |
|---|---|---|---|
| Strict §3.6.2 literal | 400 (empty→0.3→unsupported) | Would fail | "Agents MUST interpret empty value as 0.3... MUST return VersionNotSupportedError" |
| Discovery-first (§8.2 example) | 200 (exempt discovery) | 200 | Discovery example fetches without header; card precedes interaction; 0.3 exception |

**Forge's current behavior (strict §3.6.2 literal) is spec-defensible but interoperability-hostile.** It breaks the spec's own discovery example and every client (official SDK, TCK) that fetches the card without `A2A-Version`. Because the Agent Card is the entry point that tells a client how to speak to the server, requiring version negotiation *on the card endpoint itself* defeats the purpose of discovery.

**Safest interoperable behavior:** Exempt `GET /.well-known/agent-card.json` discovery from `A2A-Version` negotiation, while continuing to enforce it on all actual A2A protocol operations (message:send, message:stream, tasks/get, tasks/cancel, tasks/subscribe, tasks/list, extendedAgentCard). This matches the spec's discovery example, the official SDK, and the TCK.

---

## 3. Forge source analysis

### `packages/mezzio/src/Handler/AgentCardHandler.php` (lines 50-70)

```php
public function handle(ServerRequestInterface $request): ResponseInterface
{
    if (strtolower($request->getMethod()) !== 'get') {
        return $this->error(405, 'Method not allowed.');
    }

    try {
        $this->versions->assertSupported($request);   // <-- version negotiation applied HERE
    } catch (A2aError $e) {
        return $this->errorResponse($e);
    }
    ...
```

`AgentCardHandler::handle()` calls `$this->versions->assertSupported($request)` **before** serving the card. Any request without `A2A-Version: 1.0` gets `400 VersionNotSupportedError`.

### `packages/mezzio/src/VersionNegotiator.php` (lines 30-59)

```php
public function assertSupported(ServerRequestInterface $request): void
{
    $version = $this->resolve($request);
    if ($version === '1.0') { return; }
    throw A2aError::versionNotSupported($version);   // absent/empty -> '0.3' -> 400
}
```

Absent or empty header resolves to `'0.3'` (line 58), which fails `assertSupported()` → `versionNotSupported()` → HTTP 400. Forge implements §3.6.2 literally and strictly.

**Assessment:** Forge's version negotiation itself is spec-compliant per §3.6.2. The problem is the **scope of application**: `AgentCardHandler` applies negotiation to the discovery endpoint, which the spec's discovery example treats as version-agnostic. No production code change is made in this phase (per Part 6 constraint).

---

## 4. TCK source analysis

### `tests/compatibility/conftest.py` — `agent_card` fixture (lines 104-117)

```python
@pytest.fixture(scope="session")
def agent_card(request, sut_host):
    base = sut_host.rstrip("/")
    url = f"{base}/.well-known/agent-card.json"
    response = httpx.get(url)          # <-- NO A2A-Version header
    response.raise_for_status()        # expects 200
    card = response.json()
    ...
```

### Findings

1. **Why no headers:** The fixture follows §8.2's discovery example — `httpx.get(url)` with no headers, expecting a 200 AgentCard. It is written against the interpretation that discovery works without `A2A-Version`.
2. **Existing mechanism for configuring discovery headers:** **None.** The TCK has no `--discovery-headers`, no transport-client header config, and no fixture override for the agent-card request. The `sut_host` option only sets the base URL.
3. **Intentional or oversight:** Consistent with the spec's discovery example — likely **intentional per the spec authors' reading** (discovery precedes version negotiation), not an oversight.
4. **Do other official SDKs fetch without `A2A-Version`?** **Yes.** The official a2a-python SDK (`A2ACardResolver.get_agent_card()`, `client/card_resolver.py`) performs `httpx_client.get(target_url)` with **no `A2A-Version` header** by default (only user-supplied `http_kwargs`). The SDK's `create_client`/`minimal_agent_card` pattern is designed for bootstrapping discovery before knowing the server's version.
5. **Do TCK expectations conflict with its normative requirements?** The TCK fixture expects discovery to succeed without `A2A-Version`, which aligns with §8.2's example but conflicts with a *literal* §3.6.2 reading (empty→0.3→unsupported→400). The tension is in the spec, not the TCK. The TCK fixture is **not defective** — it reflects the spec's discovery example.

**Conclusion on the TCK:** The TCK fixture correctly encodes the spec's discovery behavior. Forge is the side that is stricter than the spec's discovery example implies. No TCK change is required; the fixture should remain unmodified.

---

## 5. Evidence from other official SDK implementations

**a2a-python SDK v1.4.1** (`/tmp/kilo-a2a-python/src/a2a/client/card_resolver.py`):

- `A2ACardResolver.get_agent_card()` → `self.httpx_client.get(target_url)` with **no `A2A-Version` header** (only `http_kwargs`, user-supplied).
- `create_client()` accepts `resolver_http_kwargs` to optionally pass headers, but defaults to none.
- `minimal_agent_card()` builds a bootstrap card solely to reach the well-known endpoint — confirming discovery precedes version knowledge.

This confirms the official SDK treats Agent Card discovery as a **pre-negotiation, version-agnostic step**, consistent with §8.2's example and the TCK fixture.

---

## 6. Reconciled Phase 19 results

### Discrepancy between transport table and aggregate counts

Phase 19's `../AUDIT-TCK-RESULTS.md` transport table shows:
- jsonrpc: passed=1, failed=0, errors=null, blocked=null, total=1
- http_json: passed=3, failed=0, errors=null, blocked=null, total=3

While the aggregate reports 4 failed and 252 errors. These are not contradictory — they reflect **what the collector recorded vs. what pytest executed**.

### Exact counts (machine-readable)

| Metric | Count | Source |
|---|---:|---|
| Collected tests | 263 | `junitreport.xml` root testsuite `tests` |
| Passed | 4 | `junitreport.xml` (263 − 4 − 252 − 3) + console "4 passed" |
| Failed | 4 | `junitreport.xml` `failures=4` + console |
| Errors | 252 | `junitreport.xml` `errors=252` + console |
| Skipped | 3 | `junitreport.xml` `skipped=3` + console |
| Overall compatibility | 3.2% | `compatibility.json` `summary.overall_compatibility` |
| MUST compatibility | 3.7% | `compatibility.json` `summary.must_compatibility` |

### What each count means

- **Passed (4):** `TestJsonRpcMethodNames::test_bindings_use_spec_method_names` (jsonrpc) + `TestRestUrlPatterns::test_url_patterns_defined`, `test_http_methods_correct`, `TestRestQueryParams::test_query_params_are_camel_case` (http_json). These are **client-side TCK constant validations with no server contact** — zero conformance evidence about Forge.
- **Failed (4):** All agent-card caching tests (`test_cache_control_present`, `test_cache_control_has_max_age`, `test_etag_present`, `test_last_modified_present`). Each called `_fetch_agent_card(sut_host)` directly and got `400` — they **did** contact Forge but could not read the card.
- **Errors (252):** Every server-interacting test ERRORed at the session-scoped `agent_card` fixture setup (`conftest.py:114` `raise_for_status()` → 400). Because the fixture is session-scoped, the single failed fetch poisoned every dependent test. **None contacted Forge's protocol operations** — they never reached SendMessage, GetTask, streaming, etc.
- **Skipped (3):** Genuine TCK capability-gated skips (extended card / push / streaming when not declared).
- **Tests that contacted the Forge server:** 5 (1 session-scoped `agent_card` fixture fetch + 4 direct caching-test fetches), all returning `400`.
- **Tests that reached an A2A protocol operation:** **0.**
- **Tests that failed during fixture setup:** 252 errors + the fixture itself.
- **Tests that never reached an A2A operation:** All 263 (the 4 passed were client-side; everything else was blocked at or before discovery).

### Per-requirement data

`compatibility.json` `per_requirement` shows 133 requirements with **all counts zero** (`passed=0, failed=0, errors=0, skipped=0`) — because the collector only records results when tests call `record()`/`assert_and_record()`, and the errored tests never reached `record()`. The 4 passed tests appear in `per_transport` (jsonrpc=1, http_json=3) but not in `per_requirement`. This is why `per_transport` "shows zero failures" while pytest reports 4 failed / 252 errors: **`null` in `per_transport` means "not recorded," not "zero."**

### Corrected Phase 19 assessment

The 4 passed tests provide **no conformance evidence**. Forge has **zero executable TCK conformance evidence** today. The blocker is entirely at agent-card discovery.

---

## 7. Alternative evaluation

### Option A — Exempt Agent Card discovery from version negotiation

Allow `GET /.well-known/agent-card.json` without `A2A-Version`; enforce negotiation on all actual A2A protocol operations.

| Criterion | Assessment |
|---|---|
| Protocol correctness | Matches §8.2 discovery example (fetches without header, expects 200); honors §3.6.1's empty-header/0.3 exception; resolves §8.1's "discovery precedes interaction" chicken-and-egg |
| Compatibility | Makes Forge interoperable with the official TCK, official a2a-python SDK, and the spec's own discovery example |
| Security | Low risk — Agent Card is public metadata (§14.3: "MAY contain public information... SHOULD NOT include sensitive credentials") |
| Changes required | Forge `AgentCardHandler.php`: skip `VersionNegotiator::assertSupported()` for the discovery endpoint (one conditional) |
| Official TCK unmodified? | **Yes** |
| Honest conformance evidence? | **Yes** — after this change, the official TCK can run against Forge unmodified |

### Option B — Require the TCK to send `A2A-Version: 1.0`

Fix the `agent_card` fixture to send `A2A-Version: 1.0`.

| Criterion | Assessment |
|---|---|
| Protocol correctness | Defensible under literal §3.6.2, but contradicts §8.2's discovery example |
| Compatibility | Would make Forge's strict behavior pass, but breaks interoperability with the official SDK and spec example (clients that discover without header get 400) |
| Changes required | TCK `conftest.py` `agent_card` fixture + possibly every transport client's discovery path |
| Official TCK unmodified? | **No** — would require modifying the pinned official TCK (prohibited by this phase's constraints) |
| Honest conformance evidence? | **No** — modifying the TCK invalidates it as official conformance evidence |

### Option C — Configurable discovery-header mechanism in the TCK

Add `--discovery-headers` or similar so implementations that enforce negotiation on discovery can opt in.

| Criterion | Assessment |
|---|---|
| Protocol correctness | Accommodates both readings |
| Compatibility | Useful but doesn't resolve the default behavior question |
| Changes required | TCK fixture + CLI option + documentation |
| Official TCK unmodified? | **No** |
| Honest conformance evidence? | Only if run with default (no headers) — same as Option A outcome for Forge |

### Option D — Other resolution

None supported by concrete evidence beyond A/B/C.

### Evaluation conclusion

**Option A is the recommended resolution.** It:
- Aligns Forge with the spec's discovery example (§8.2) and §8.1's discovery-precedes-interaction framing.
- Restores interoperability with the official TCK (unmodified) and official SDK.
- Requires a minimal, targeted Forge change (exempt discovery from version negotiation).
- Preserves version negotiation on all actual protocol operations (§3.6.2 remains fully enforced for message:send, tasks/get, etc.).
- Can honestly produce official TCK conformance evidence afterward.

Options B and C require modifying the official TCK, which this phase prohibits and which would invalidate the results as official conformance evidence.

---

## 8. Final recommendation

**Adopt Option A:** Exempt `GET /.well-known/agent-card.json` discovery from `A2A-Version` negotiation in Forge's `AgentCardHandler`, while retaining strict version negotiation on all actual A2A protocol operations.

**Rationale:**
1. The spec's own discovery example (§8.2, line 1826) fetches `/.well-known/agent-card.json` without `A2A-Version` expecting success.
2. The official a2a-python SDK fetches the card without `A2A-Version` by default.
3. The TCK fixture (unmodified, official) fetches without `A2A-Version` expecting success.
4. §3.6.1 explicitly carves out the empty-header/0.3 case, acknowledging clients may arrive without a version.
5. §8.1 positions discovery as preceding interaction — the client needs the card to know what version to use.
6. Forge's strict literal §3.6.2 reading is defensible in isolation but creates a chicken-and-egg that blocks all interoperability.

**Do not implement production changes in this phase.** The change is documented here for a later implementation phase.

If the specification remains ambiguous (it does — §3.6.2 literal vs. §8.2 example), the safest interoperable behavior is Option A, with the ambiguity explicitly documented (see §10).

---

## 9. Minimal implementation or upstream correction plan

## 9. Implementation (Phase 20 — complete)

### Forge production change

**File:** `packages/mezzio/src/Handler/AgentCardHandler.php`

**Change:** `handle()` now skips `VersionNegotiator::assertSupported()` when no `A2A-Version` is supplied (header or request parameter), serving discovery without negotiation. When a version IS explicitly supplied, it is still negotiated: `1.0` is served, anything else is rejected with `versionNotSupported()` (HTTP 400 / RPC -32009). Actual A2A protocol operations (`JsonRpcHandler`, `RestHandler`) keep enforcing negotiation unconditionally and are untouched.

`VersionNegotiator.php` itself was **not** modified — no Core version semantics changed.

**Key behavior table (verified by regression tests + live server + TCK):**

| Request | Result |
|---|---|
| Agent Card discovery, no `A2A-Version` | HTTP 200 + card |
| Agent Card discovery, `A2A-Version: 1.0` | HTTP 200 + card |
| Agent Card discovery, `A2A-Version: 0.3` (unsupported) | HTTP 400 `VERSION_NOT_SUPPORTED` |
| Protocol operation (message:send), no header | HTTP 400 / RPC -32009 (negotiation still enforced) |
| Protocol operation, `A2A-Version: 1.0` | Existing behavior preserved |
| Protocol operation, unsupported version | Existing rejection preserved |

### Regression tests added

- `packages/mezzio/tests/Handler/AgentCardHandlerTest.php`:
  - `discoversCardWithoutVersionHeader` — GET without header → 200 + valid card
  - `rejectsUnsupportedVersionOnDiscovery` — GET with `0.3` → 400 `VERSION_NOT_SUPPORTED`
- `packages/mezzio/tests/Handler/JsonRpcHandlerTest.php`:
  - `versionlessProtocolRequestIsRejectedBeforeDispatch` — versionless message:send → RPC -32009, executor not run
- `packages/mezzio/tests/Handler/RestHandlerTest.php`:
  - `versionlessProtocolRequestIsRejected` — versionless message:send → HTTP 400 `VERSION_NOT_SUPPORTED`

### TCK change

**None.** The official TCK fixture (`conftest.py`) correctly encodes the spec's discovery behavior and was kept completely unmodified.

**TCK re-run (Phase 20):** `run_tck.py --sut-host http://127.0.0.1:8098 --transport jsonrpc,http_json --media-type-spec-version 1.0.0`

Result: **57 passed, 52 failed, 154 skipped, 0 errors, 0 blocked; overall compatibility 27.4%** (was 4 passed / 252 errors / 3.2% in Phase 19). All 252 discovery errors resolved — server-interacting protocol tests now execute. Remaining failures are documented in `../AUDIT-TCK-RESULTS.md` §Part 6 and classified per the Phase 19 scheme (JSON-RPC error-code mapping, HTTP+JSON content type/data model, discovery caching headers, and a base-path mismatch where the TCK posts JSON-RPC to root while Forge serves it at `/a2a`). None of these remaining failures were fixed in this phase; they are recommended follow-up work.

### TCK results preserved

- `tck-results/` — Removed (stale Phase 20 `compatibility.json`; findings incorporated into `../AUDIT-TCK-FAILURE-ANALYSIS.md` §3–§11)
- `evidence/phase19/` — Phase 19 results preserved as historical evidence

---

## 10. Remaining uncertainties

1. **Spec ambiguity:** §3.6.2's literal reading (empty→0.3→VersionNotSupportedError on *all* requests) vs. §8.2's discovery example (fetch without header, expect 200). The spec does not explicitly exempt discovery. Option A is the safest interoperable choice but is an interpretation, not an explicit requirement.
2. **Whether the A2A working group intends discovery to be version-exempt:** Not stated in v1.0.0. A future spec clarification could change this.
3. **Impact on cached/discovered cards:** If a client caches a card fetched without version, then sends `A2A-Version: 1.0` on operations, that's consistent — no conflict.
4. **Whether other Forge entry points (e.g. `/extendedAgentCard`) should also be exempt:** No — extended card is an authenticated protocol operation (§3.1.11, §13.3), not public discovery. Version negotiation correctly applies there.

---

## Deliverables status

| # | Deliverable | Location | Status |
|---|---|---|---|
| 1 | Agent Card / Version Negotiation audit | `AUDIT-AGENT-CARD-VERSION-NEGOTIATION.md` | Complete (this document) |
| 2 | Phase 19 results factual correction | `../AUDIT-TCK-RESULTS.md` | Updated with reconciliation note (§6) |
| 3 | Phase 20 implementation + TCC results | `AUDIT-AGENT-CARD-VERSION-NEGOTIATION.md` (§9), `../AUDIT-TCK-RESULTS.md` (Phase 20 section) | Complete |
| 4 | Production change | `packages/mezzio/src/Handler/AgentCardHandler.php` | Implemented |
| 5 | Regression tests | `packages/mezzio/tests/Handler/{AgentCardHandler,JsonRpcHandler,RestHandler}Test.php` | Implemented |
| 6 | Protocol matrix | `../../protocol/AUDIT-PROTOCOL-MATRIX.md` | Updated with Phase 20 TCK verification note |

---

**End of report.**
