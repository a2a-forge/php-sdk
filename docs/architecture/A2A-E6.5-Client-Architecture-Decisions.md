# A2A Forge — E6.5 Client Architecture Decisions

Status: **Implemented (Stage B complete).** This document records where the native protocol client
lives, what it depends on, and the exact timeout / error / state-mapping
semantics its tests will pin. It is the governing decision record for E6.5;
deviations from earlier stage documents are listed explicitly in §9 instead
of being silently absorbed. Implementation outcome:
`docs/a2a-forge/E6.5-Implementation-Report.md`.

Scope of E6.5: (1) extract a framework-independent native A2A protocol client
implementing CORE's `A2aClientInterface` over the E6.4 bounded HTTP transport,
including Agent Card discovery and the F-A9 lossless state mapping;
(2) prove live interoperability between two independently running PHP agents
(researcher + coordinator) over loopback HTTP with no Mona classes and no
mocked end-to-end delegation.

Non-goals: no Mona changes (cutover stays E6.6), no CORE contract changes,
no streaming/push/auth/signing, no publishing, no sibling repositories, no
E6.6 work.

## 1. Verified contract inventory (Stage A inspection)

All findings below were read from the current tree at E6.5 start
(A2A Forge HEAD `000bd4c`, agent HEAD `b70a6b0`). Mona unchanged.

| Surface | Verified shape | Consequence for the client |
|---|---|---|
| `src/A2aClientInterface.php:21-34` | `sendMessage(ExecutionRequest, ?float $budgetSeconds = null)`, `submitTask(ExecutionRequest, ?string $messageId = null)`, `getTask(taskId, contextId)`, `cancelTask(taskId, contextId)`, `waitForTask(taskId, contextId, float $timeoutSeconds = 300.0, int $pollIntervalMs = 500)`; docblock: budget is a *wait budget*, expiry returns a non-terminal result carrying the task handle, a client-side timeout is never a task failure | The client implements exactly these five operations; optional capability interfaces stay unimplemented in E6.5 (§6) |
| `src/A2aTaskState.php:18-71` | Nine cases; `fromProtocolValue()` throws on unknown values and on `TASK_STATE_UNSPECIFIED` | F-A9 lossy mapping (§5) is implementable with `tryFrom()` + explicit `Unspecified` handling; no CORE change needed |
| `src/A2aError.php:25-173` | Private constructor; named factories only (`internalError`, `invalidAgentResponse`, `taskNotFound`, …); carries rpcCode/httpStatus/status/reason/metadata | Remote error envelopes cannot be re-instantiated losslessly through factories alone → remote code/reason are preserved in result metadata (§4) |
| `src/ExecutionResult.php:24-33`, `src/A2aMessage.php:39-63` | `ExecutionResult(taskId, contextId, state, messages, artifacts, ?error, metadata)`; `A2aMessage::fromArray()` tolerates missing fields | Response parsing needs no new CORE DTO; `fromArray()` is reused for `status.message` |
| `src/AgentCardData.php:29-91`, `src/SkillData.php:22-48` | Full card DTO with `toArray()`; **no** `fromArray()` parser exists | Card parsing lives in the client package (§7); CORE stays unchanged |
| `src/A2aProtocol.php:16-66` | `VERSION = '1.0'`, method names (`SendMessage`, `GetTask`, `CancelTask`), `BASE_PATH = '/a2a'`, `AGENT_CARD_PATH`, `HEADER_VERSION = 'A2A-Version'`, roles `ROLE_USER`/`ROLE_AGENT` | All wire constants the client needs already exist in CORE |
| `packages/mezzio/src/Handler/JsonRpcHandler.php:122-138,402-418` | JSON-RPC envelope `{jsonrpc, id, result: {task}}`; `configuration.returnImmediately` switches submit vs. blocking run; `messageId` is the idempotency key; role must be `ROLE_USER` | Client sends `messageId` + `role: ROLE_USER`; async submit sets `returnImmediately: true` |
| `packages/mezzio/src/ErrorResponseFactory.php:22-62` | REST error = google.rpc.Status body; JSON-RPC error = `{code, message, data: <Status>}` with `data.details[0].reason` | Client parses both envelope shapes and preserves `data` reason/code (§4) |
| `packages/mezzio/src/VersionNegotiator.php:30-59` | Absent `A2A-Version` header means `0.3` and is **rejected**; only `1.0` (major.minor) accepted | Every client request must send `A2A-Version: 1.0`; a headerless client would fail against our own server |
| `packages/mezzio/src/Handler/RestHandler.php:89-113` | HTTP+JSON binding: `POST {base}/message:send`, `GET {base}/tasks/{id}`, `POST {base}/tasks/{id}:cancel`; direct Task objects, Status error bodies | REST binding is a possible second client binding later; E6.5 ships JSON-RPC only (§3) |
| `packages/mezzio/src/A2aObjectFactory.php:38-117` | Task object: `{id, contextId, status: {state, timestamp, message?}, artifacts?}`; completed tasks carry a synthetic `result` artifact under `artifacts[0].parts[0].text` | Client populates `ExecutionResult.messages` from `status.message` and `artifacts` verbatim |
| `packages/client-http/src/BoundedHttpClientInterface.php:28-41` | `sendBounded(RequestInterface, float): ResponseInterface`; HTTP error responses are *returned*, not thrown | Client feature-detects `instanceof BoundedHttpClientInterface`; timeout claims exist only on that path |
| `packages/client-http/src/ResponseSizeExceededException.php:19` | Implements PSR-18 `ClientExceptionInterface`; carries `limitBytes`/`observedBytes` | Size violations surface as transport failures with category `response_too_large` (§4) |

**Stage A conclusion: CORE contracts suffice unchanged.** No CORE edit is
required or permitted in E6.5. The only CORE oddity is the dangling
`{@see BoundedHttpClientInterface}` docblock reference in
`A2aClientInterface.php:15` (the interface moved to client-http in E6.4);
correcting that comment is a docs-only CORE touch and is deferred out of
E6.5 to avoid reopening the CORE boundary suite mid-stage.

## 2. Approval basis

The E6.5 brief directs evaluating a **new** client package (Option A) and,
contingent on the assessment confirming it, building the harness against it.
This document is that assessment. Proceeding to Stage B is therefore
brief-approved **provided** the assessment holds — it does (§1: contracts
suffice; §3: Option A is the only option consistent with the standards below).

Two standards/artifacts pull the other way and are addressed head-on so the
decision is auditable rather than silently assumed:

1. **E6.0.1 WS6** placed the native client inside `a2a-forge/client-http`
   (`Native HTTP client, BoundedHttpClientInterface, ClientConfig, card
   discovery, F-A9 mapping`) with the graph rule "sibling edges only toward
   core". E6.4 already narrowed that row (transport-only extraction,
   documented as deviation G-2 in `docs/ARCHITECTURE.md`): the protocol
   client was deferred as future work consuming the transport via
   `instanceof` feature detection. E6.5 completes the deferred half.
2. **E6.0.1 dependency rule** "dependencies point toward core only" would
   forbid a `client → client-http` edge. §3 amends the graph with exactly
   one additional **acyclic, downward** edge (`client → client-http → core`)
   and records why the rule's intent (no cycles, no upward/sideways coupling
   between peers of equal layer) is preserved: client-http is a strictly
   lower layer (transport) than client (protocol orchestration); mezzio and
   storage-sqlite remain independent of both.

If the owner prefers the strict E6.0.1 reading, the fallback is Option C
(protocol client inside client-http). §3 records why that was rejected;
either way the choice is now explicit and reversible before release.

## 3. Package placement — options assessed

### Option A — New package `a2a-forge/client` **[DECIDED]**

- Location: `packages/client/` in this monorepo; namespace
  `A2aForge\Client\Protocol\` (sibling of client-http's
  `A2aForge\Client\Http\`; the E6.4 namespace override leaves this space free).
- Requires: `a2a-forge/core ^1.0`, `a2a-forge/client-http ^1.0`,
  `psr/http-client`, `psr/http-message`, `psr/http-factory`.
  Dev: `phpunit/phpunit`, `laminas/laminas-diactoros` (real PSR-7/17 doubles
  for tests — the same dev pattern as the mezzio package).
- The client code references **no** Guzzle classes. It depends on client-http
  for exactly one thing: the `BoundedHttpClientInterface` capability contract
  (feature-detected via `instanceof`). Guzzle arrives transitively through
  client-http's own requirements; hosts may equally supply any other
  PSR-18/bounded implementation.
- Pros: protocol orchestration (submit/poll/cancel/discovery/F-A9) is a
  distinct responsibility from transport mechanics (timeouts/size/redirects);
  either half is reusable and testable without the other; matches the E6.4
  narrowing note ("a native protocol client … is future work that will
  consume this transport via instanceof feature detection"); keeps
  client-http a pure transport package whose boundary test forbids protocol
  references.
- Cons: one more package to publish; one sibling edge not in the E6.0.1
  graph (amended in §2/§9).

### Option B — Client inside CORE **[REJECTED]**

CORE must stay zero-dependency and PSR-free (boundary-tested). A protocol
client inherently builds HTTP requests and consumes transports, so it cannot
live in CORE without breaking the package's founding invariant. The client
*contracts* already live in CORE (`A2aClientInterface` + optional capability
interfaces) — that is the correct split and E6.5 does not disturb it.

### Option C — Protocol client inside `client-http` **[REJECTED]**

This was the E6.0.1 WS6 plan. Rejected for E6.5 because: (a) E6.4 has since
established client-http as the *transport* package with a boundary test that
forbids protocol/sibling references — adding orchestration, discovery and
F-A9 mapping would reverse that established boundary; (b) protocol users
with non-Guzzle bounded transports would be forced into the Guzzle-carrying
transport package's orchestration code path; (c) `ClientConfig`, discovery
and polling are protocol policy, not HTTP mechanics — the same layering
argument that puts `ServerConfig` in mezzio rather than CORE. The cost is
the §2 graph amendment, accepted explicitly.

### Binding scope

E6.5 ships the **JSON-RPC binding only** (POST to the configured endpoint).
The HTTP+JSON/REST binding (`RestHandler` routes) is deferred: it needs no
new contracts, and adding it before the JSON-RPC client is proven live would
double the wire-fixture surface for no E6.5 acceptance benefit. Deferred
bindings/capabilities are listed in §6.

## 4. Client design

### Classes (all in `A2aForge\Client\Protocol\`)

| Class | Responsibility |
|---|---|
| `ClientConfig` | Immutable, aggregated-validation config (mirrors mezzio `ServerConfig`): `endpoint` (required, structural http(s) URL), `protocolVersion` (default `A2aProtocol::VERSION`), `transportTimeoutSeconds` (default `330.0`, finite `> 0`), `discoveryPath` (default `A2aProtocol::AGENT_CARD_PATH`, normalized like the server side), `agentCardUrl` (optional full override URL), `pollIntervalMs` (default `500`, `> 0`). `fromArray()` accepts flat keys (`endpoint`, `protocol_version`, `transport_timeout_seconds`, `discovery_path`, `agent_card_url`, `poll_interval_ms`, optionally nested under `a2a-forge.client`). No environment reads |
| `InvalidClientConfigException` | Carries `list<string> $problems` (all detected problems, deterministic order) — same pattern as `InvalidServerConfigException` |
| `JsonRpcA2aClient` | Implements CORE `A2aClientInterface` (the five core operations only). Constructor: `(ClientConfig, ClientInterface $http, RequestFactoryInterface $requests, StreamFactoryInterface $streams)`. No container, no globals, no retries |
| `AgentCardDiscovery` | `fetch(ClientConfig): AgentCardData` over bounded/plain transport; `parseArray(array): AgentCardData` parser (also unit-testable standalone). Throws `AgentCardDiscoveryException` on transport failure, non-2xx, invalid JSON, or missing required fields (`name`, `description`) — never a silent fallback card |
| `AgentCardDiscoveryException` | `RuntimeException`, previous exception preserved when wrapping transport failures. Messages never embed credentials |

### Request construction

- `POST {endpoint}` with headers `Content-Type: application/json`,
  `Accept: application/json`, `A2A-Version: {protocolVersion}` (§1:
  headerless requests are rejected by our server as version `0.3`).
- Envelope: `{jsonrpc: "2.0", id: <int sequence>, method, params}`.
- Message serialization: `messageId` (request message id, or the
  `submitTask` override), `contextId`, `role` mapped `user → ROLE_USER`
  (CORE `A2aMessage` default role is `'user'`; the wire role must be
  `ROLE_USER` per the server contract), `parts` verbatim, `metadata`
  verbatim. `taskId` is included when the `ExecutionRequest` carries one
  (continuation semantics; servers decide existence).
- `acceptedOutputModes` → `configuration.acceptedOutputModes` when non-empty.
- `SendMessage` params: `{message, configuration: {returnImmediately, ...}}`.
  `configuration` is omitted entirely for a plain blocking send.
- `GetTask`/`CancelTask` params: `{id: taskId}` (server reads `params.id`).

### Transport use

- If the injected client `instanceof BoundedHttpClientInterface`, every
  request goes through `sendBounded()` with an explicit per-request timeout
  (§5). Otherwise requests go through PSR-18 `sendRequest()` and the client
  makes **no** timeout claim — the operator chose an unbounded transport;
  this is documented, never hidden.
- The client never constructs transports, never sets TLS options, never logs
  URLs/headers/bodies, and performs no retries of its own. (Polling loops
  are operation semantics, not transport retries: each poll is a fresh,
  individually-bounded `GetTask`.)

### Response handling

1. Body is decoded as JSON. (With the bounded transport the body is already
   size-limited by client-http; with a plain PSR-18 client, boundedness is
   the transport's responsibility — the client does not cast unbounded
   bodies beyond what the transport returned.)
2. **JSON-RPC error envelope** (`error` key present, any HTTP status):
   → `Failed` `ExecutionResult`, `error = A2aError::internalError(message)`
   (the only lossless-preserving factory available without a CORE change),
   metadata: `a2a.remote_error_code` (int, when numeric),
   `a2a.remote_error_reason` (string, from `error.data.details[0].reason`
   when present, else `error.data.status`), `a2a.http_status` (int).
   A 404 task-not-found therefore surfaces as a failed result carrying
   code `-32001` / reason `TASK_NOT_FOUND`, distinguishable from transport
   failure. It is **not** thrown: `A2aClientInterface` has no throws contract
   and callers (coordinators) branch on result state.
3. **HTTP error status without a parseable envelope**: → `Failed`, metadata
   `a2a.transport_error = 'http_error'`, `a2a.http_status`.
4. **Transport exception** (`ClientExceptionInterface` from the transport):
   → `Failed` (or still-running, §5), metadata `a2a.transport_error` category:
   `response_too_large` (`ResponseSizeExceededException`), `timeout`
   (exception chain message matches `/timed?\s*out|timeout/i` — curl/Guzzle
   wording; a documented heuristic, since PSR-18 has no timeout taxonomy),
   else `connection`. The original exception is not propagated as a result
   error object (results carry protocol errors); its category + a generic
   message are recorded. Invalid timeout *arguments* remain
   `InvalidArgumentException` (programmer error, not a remote outcome).
5. **Invalid success payload** (non-JSON, missing `result.task`, non-object
   task): → `Failed`, `a2a.transport_error = 'invalid_response'`,
   `A2aError::invalidAgentResponse(...)`.
6. **Task object**: `id`/`contextId` strings (falling back to the request's
   context / expected task id when absent), `status.state` mapped per §5/F-A9,
   `status.message` → `messages` via `A2aMessage::fromArray()`, `artifacts`
   copied verbatim, and `status.message` text is never synthesized. If a
   peer puts an `error` object on the task/status, its message becomes the
   result error. HTTP 4xx/5xx **with** a valid task payload is parsed as a
   task (some peers answer tasks with non-200); the status is recorded in
   metadata `a2a.http_status` when non-2xx.

## 5. Timeout semantics (pinned)

Vocabulary follows E6.0.1 WS3 unchanged: `transportTimeoutSeconds` (per HTTP
request, client-http/ClientConfig-owned, default 330),
`blockingBudgetSeconds` (per blocking call, method-parameter-owned),
`executionTimeoutSeconds`/`leaseSeconds` (server-side, never the client's).

- **No enforced inequality** between transport timeout and blocking budget.
  Per-request timeout = `transportTimeoutSeconds`, further capped by the
  remaining budget when a budget applies. All values must be finite and
  `> 0`; violations are `InvalidArgumentException` before any I/O.
- **`sendMessage($req, null)`** — one blocking `SendMessage` request
  (governed by the transport timeout). On transport timeout: if the request
  carries a `taskId` (continuation), return still-running `Working` with that
  handle; otherwise return `Failed` with `a2a.transport_error = 'timeout'`.
  Rationale for the deviation from WS3's shorthand ("blocking send →
  still-running"): a timed-out blocking request yields **no server-issued
  task handle** (servers assign ids; a client-invented id that the server
  never acknowledged would be a dishonest handle — Mona's local-id behaviour
  is precisely the wart the generic client must not inherit). A client
  timeout is still never reported as a *task* failure of remote work — the
  result is a transport failure, and §5's budget path below is the supported
  way to obtain a handle within a wait budget.
- **`sendMessage($req, $budget)`** — submit with `returnImmediately: true`
  (obtains the server-issued handle immediately), then poll `GetTask` until
  terminal or budget expiry. Poll transport failures are remembered (last
  category) and polling continues until the deadline. On expiry: return the
  last observed non-terminal state (or `Working` if only the submit response
  was seen… submit responses are `Submitted`; the pinned fallback is the
  submit state) with metadata `a2a.still_running = true` (+
  `a2a.transport_error` when the last poll failed). A terminal submit
  response (defensive: non-conforming peer) is returned as-is.
- **`submitTask`** — one async request; transport failure → `Failed` result
  (taskId = request taskId or `''`, contextId = request context). The
  `$messageId` parameter overrides the message id for idempotent resubmission.
- **`waitForTask`** — polls until terminal or `timeoutSeconds` elapses;
  poll transport failures do not abort the wait (deadline governs); on
  expiry returns the last observed state with `a2a.still_running = true`.
  Validates `timeoutSeconds > 0` finite and `pollIntervalMs > 0`
  (`InvalidArgumentException`).
- **`getTask`/`cancelTask`** — single requests; outcomes per §4 (remote
  `TASK_NOT_CANCELABLE` etc. arrive as failed results with preserved
  code/reason metadata).

### F-A9 lossless state mapping (pinned; resolves E6.0.1 OPEN #4 for the client)

Carrier: `ExecutionResult.metadata` keys `a2a.remote_state_raw` (string) and
`a2a.state_unmapped` (`true`), present **iff** the mapping was lossy.
Fallback state is always `Failed`; unknown states are never mapped to
`Working`/`Submitted`.

| Wire `status.state` | Local state | `a2a.state_unmapped` | `a2a.remote_state_raw` |
|---|---|---|---|
| missing key or `null` | `Failed` | `true` | `"<missing>"` |
| non-string (int/bool/array/object) | `Failed` | `true` | JSON encoding of the value, capped at 256 chars |
| `""` | `Failed` | `true` | `""` |
| unknown string (e.g. `TASK_STATE_FUTURE`) | `Failed` | `true` | exact string, capped at 256 chars |
| `TASK_STATE_UNSPECIFIED` | `Failed` | `true` | `"TASK_STATE_UNSPECIFIED"` |
| any of the other 8 protocol values | that state | absent | absent |

Decisions taken here (was OPEN in E6.0.1): sentinel is the literal string
`"<missing>"`; **all** raw values are capped at 256 characters (unknown
strings included — metadata must stay bounded regardless of peer behaviour).
The CORE-side half of F-A9 (single history diagnostic at `finishWithResult`,
key stripping) remains E6.0.1 WS4 future work and is unaffected: until it
lands, generic-client results simply carry the keys as ordinary metadata
(visible, not lost).

## 6. Deferred capabilities (explicitly not in E6.5)

- `StreamingA2aClientInterface` — the mezzio server's streaming is currently
  buffered, not SSE-incremental; a streaming client over a buffered
  transport must not advertise `streaming=true` (E6.0.1 OPEN #2 unchanged).
- `TaskListClientInterface`, `ExtendedCardClientInterface` — optional
  capabilities; the five core operations prove interoperability without them.
- HTTP+JSON/REST client binding (§3).
- Push notifications, authentication headers/signing: header injection is a
  host concern; the client sends only the §4 headers. (Hosts needing auth
  headers wrap the transport themselves — out of scope, not silently added.)

None of these are stubbed with fake successes; the classes simply do not
implement the optional interfaces.

## 7. Agent Card discovery

- URL: `agentCardUrl` when configured; otherwise
  `scheme://authority` of `endpoint` + `discoveryPath`. (Origin-rooted
  derivation: our servers mount discovery at the origin, never prefixed by
  `basePath`. Proxied/prefixed deployments set `agentCardUrl` explicitly.)
- GET with the same `A2A-Version` header; bounded by
  `transportTimeoutSeconds` when the transport is bounded.
- Requires HTTP 2xx and a JSON object; `name` and `description` must be
  non-empty strings. `supportedInterfaces`, `capabilities`, `skills`
  (via `SkillData`), modes, `provider`, `documentationUrl`,
  `securitySchemes`, `securityRequirements`, `extensions` are mapped when
  present and correctly typed; mistyped optional fields are ignored
  (documented leniency), mistyped required fields fail with
  `AgentCardDiscoveryException`. No silent fallback card, ever.
- Discovery is a separate, explicit step: `JsonRpcA2aClient` itself does not
  auto-discover (endpoint is configuration, discovery is verification). The
  harness coordinator composes `AgentCardDiscovery` + the client explicitly.

## 8. Live harness plan (Stage B, after this document)

Location: `integration/two-agent/` in this repository (not a package; no
production code). Two PHP processes, loopback HTTP only, separate SQLite
databases, separate ports, no shared container/store/objects, no Mona
classes anywhere (grep gate):

- `server/router.php` — PHP built-in-server router script, one per agent
  process: builds `ServerConfig` + `AgentServer::create()` with
  `SqliteTaskStore`, `StaticAgentCardProvider`, a deterministic executor,
  and dispatches the discovery / JSON-RPC / REST paths to the real mezzio
  handlers (the route table follows `A2aRouteRegistrar::definitions()`).
- `worker.php` — runs CORE `TaskWorker` against the same agent's database.
- Executors: researcher is deterministic/keyword-scripted (normal answer,
  delayed answer, cancel-aware hold, instant failure). Coordinator discovers
  the researcher card over HTTP, delegates via `JsonRpcA2aClient::
  sendMessage` with a client budget, and returns the researcher's text (or
  propagates failure as its own task failure) — real delegation, no LLM.
- `TwoAgentInteropTest` (PHPUnit, spawns processes via `proc_open`, free
  loopback ports, readiness = successful card fetch): discovery (default +
  custom path + invalid card + unavailable), blocking execution, async
  submit/poll/result, idempotent duplicate submit (same messageId),
  persistence across researcher restart, cancellation (active + completed),
  peer unavailable, short client budget → still-running then collect,
  HTTP 500 vs connection-refused, unknown remote state → `Failed` +
  F-A9 metadata (fake peer), oversized response rejected
  (`response_too_large`). Teardown kills children; no orphan processes.

The harness depends on mezzio + storage-sqlite + client (path repositories,
development scaffolding exactly like the packages). It proves the F-E3-1
class of claim — live coordinator→researcher delegation — without Mona.

## 9. Deviations / amendments recorded

| # | Deviation | Authority |
|---|---|---|
| D-1 | Native client lands in new package `a2a-forge/client` instead of inside `client-http` (E6.0.1 WS6) | This document §3 (Option A); E6.4 deviation G-2 already deferred the client out of client-http |
| D-2 | Dependency graph gains one downward sibling edge `client → client-http`; "siblings only toward core" amended accordingly (mezzio/storage unaffected; still acyclic) | §2, §3 |
| D-3 | `sendMessage` transport-timeout without a known server handle returns `Failed`+`transport_error=timeout` instead of a fabricated still-running handle (WS3 shorthand narrowed; budget path still returns still-running with a real handle) | §5 |
| D-4 | F-A9 sentinel pinned to `"<missing>"` and raw-state cap pinned to 256 chars for all lossy values (E6.0.1 OPEN #4) | §5 |
| D-5 | Remote JSON-RPC error codes/reasons are preserved in metadata rather than reconstructed `A2aError` objects (CORE factory-only construction) | §4 |

No other E6.0.1 decision is altered. Items still OPEN after E6.5: sibling
repo creation + credentials, split tooling choice, `streaming=true`
advertisement policy.

## 10. Acceptance gates (Stage B)

1. `packages/client` installs independently (`composer validate`,
   `check-platform-reqs`); boundary test: no Guzzle/Mezzio/Mona references
   in `src/`, production `require` exactly
   `{php, a2a-forge/core, a2a-forge/client-http, psr/http-client,
   psr/http-message, psr/http-factory}`.
2. Unit suite (fake bounded transport + fake PSR-18): every §4 outcome row,
   every §5 timeout path, every F-A9 matrix row, discovery
   success/failure rows, config validation aggregation.
3. Live harness green (§8 scenarios) over real loopback HTTP between two
   processes; Mona grep gate over harness + client sources returns nothing.
4. No regressions: CORE / storage-sqlite / mezzio / client-http suites at
   their E6.2–E6.4 baselines; root PHPCS exit 0; Mona suites at baseline
   (573/24/7 + known stale agent-runtime failure) with Mona untouched
   (`git status` clean outside the harness/package work).
5. Docs: `packages/client/README.md`, `docs/ARCHITECTURE.md` (client
   section + matrix row), `docs/a2a-forge/E6.5-Implementation-Report.md`.
   Local commits only; no push.
