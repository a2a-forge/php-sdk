# A2A Forge — Architecture & Package Boundary

This document describes what belongs in `a2a-forge/core`, what deliberately
stays outside it, and how the planned package graph will grow. It is the
extracted-package counterpart of the extraction architecture (E6.0/E6.0.1);
the public package contains no host-specific code.

## Layers

```
┌─────────────────────────────────────────────────────────────┐
│ Host application (e.g. any third-party app)          │
│  - agent registry / orchestration, MCP, LLM tools             │
│  - configuration arrays, env vars, bins, process hosting      │
│  - adapters between host types and A2aForge\Core types        │
└───────────────┬─────────────────────────────────────────────┘
                │ depends on
┌───────────────▼─────────────────────────────────────────────┐
│ a2a-forge/mezzio          a2a-forge/storage-sqlite             │
│  PSR-15 handlers,          durable TaskStoreInterface impls,  │
│  routing, composition,     protocol client (client),          │
│  typed server config       bounded transport (client-http)    │
└───────────────┬─────────────────────────────────────────────┘
                │ depends on
┌───────────────▼─────────────────────────────────────────────┐
│ a2a-forge/core  (this repository root)                        │
│  Protocol types, task states/transitions, lifecycle service,  │
│  executor/store/listener/card/client contracts, in-memory     │
│  store, static card provider, task worker loop                │
└───────────────────────────────────────────────────────────────┘
```

Dependencies point **toward core**. The single deliberate exception is
`client → client-http` (bounded transport is a strictly lower layer than
protocol orchestration; E6.5 decision doc §3) — still acyclic, and mezzio /
storage-sqlite stay independent of both. Core never depends on an
integration, a framework, or a host. There are no cycles.

## What belongs in CORE

- Protocol vocabulary: `A2aProtocol` constants, `Message`, `AgentCardData`,
  `SkillData`, `A2aError`, `TaskState` (nine states + transition matrix).
- Execution contracts: `ExecutionRequest`, `ExecutionResult`,
  `ExecutionEvent`/`ExecutionEventType`/`ExecutionEventSink`,
  `AgentExecutorInterface`, `ResumableAgentExecutorInterface`.
- Lifecycle: `TaskExecutionService` (sole owner of lifecycle persistence),
  `TaskRecord`, `InvalidStateTransitionException`, `AgentMismatchException`.
- Persistence port: `TaskStoreInterface` (including `appendDiagnostic`, which
  bypasses listeners by contract) + reference `InMemoryTaskStore`.
- Optional persistence-read capability: `TaskEventCursorReaderInterface`
  with `TaskEventPage`/`TaskSnapshot` (S0/G3) — database-sequence cursor
  reads over a task's persisted event history. Deliberately separate
  from `TaskStoreInterface` so existing store implementations are not
  broken; hosts feature-detect it. This is a persistence-read capability
  only: no streaming, polling, subscription, or live-notification
  mechanism is implied.
- Observation: `TaskLifecycleListener`, `ListenerFailureHandlerInterface`.
- Agent card: `AgentCardProviderInterface`, `StaticAgentCardProvider`.
- Client contracts: `A2aClientInterface` and optional capability interfaces
  (`StreamingA2aClientInterface`, `TaskListClientInterface`,
  `ExtendedCardClientInterface`).
- Runners/helpers: `TaskWorker` (claim/lease loop over the store+service;
  logging via injected callable, no process-global side effects),
  `ForwardingEventSink` (persists each event first, then notifies the
  lifecycle listener and the downstream sink — both exception-isolated
  since S0/G0, with durable diagnostics and an optional failure handler).

## Why CORE has zero PSR dependencies

CORE sources refer only to PHP-native types. Consequences, all deliberate:

- The package installs and tests with **no Composer runtime dependencies**;
  `composer require a2a-forge/core` cannot drag a framework into a host.
- Hosts compose objects explicitly (`new TaskExecutionService($executor,
  $store, $listener, 'my-agent')`); there is no container, service locator,
  configuration array, or environment access anywhere in `src/`.
- Transport concerns (HTTP requests/responses, bounded clients, streaming
  transports) are integration-package responsibilities. `BoundedHttpClientInterface`
  therefore lives in the planned `client-http` package, not here — it extends
  PSR-18, and keeping it in core would force a PSR dependency on every user.
- A server requires an explicitly supplied `TaskStoreInterface`; there is no
  default storage driver and no default agent id. Missing persistence fails
  at composition time, loudly, in host code — never silently in core.

## What stays in the host (any adopter)

- Agent registries, coordinator/orchestration models, delegation tools.
- Adapters between host types (e.g. a host's DomainKernel/AgentModel) and core
  types, MCP/LLM integration, capability resolution/population.
- Durable-process hosting: bins, workers' SAPI settings, signal handling.
- Configuration formats: config arrays, environment variables, driver-name
  strings → concrete store/executor selection.
- Legacy compatibility classes during migration (see below).

## Planned package graph

| Package | Responsibility | Status |
|---|---|---|
| `a2a-forge/core` | This package (repo root) | Released extraction (E6.1) |
| `a2a-forge/mezzio` | Mezzio integration: PSR-15 handlers, route registrar, generic composition root, typed server config | Extracted (E6.3), under `packages/mezzio/` |
| `a2a-forge/storage-sqlite` | PDO-SQLite `TaskStoreInterface` | Extracted (E6.2), under `packages/storage-sqlite/` |
| `a2a-forge/storage-postgresql` | PDO-PostgreSQL `TaskStoreInterface` + `TaskListStoreInterface` + `TaskEventCursorReaderInterface` | Extracted (E6.2), under `packages/storage-postgresql/` |
| `a2a-forge/client-http` | Bounded HTTP transport: `BoundedHttpClientInterface` + Guzzle implementation with enforced timeouts/size limits (no protocol client) | Extracted (E6.4), under `packages/client-http/` |
| `a2a-forge/client` | Native JSON-RPC protocol client (`A2aClientInterface`), `ClientConfig`, Agent Card discovery, F-A9 state mapping | Extracted (E6.5), under `packages/client/` |
| streaming / push / auth / signing / observability / CLI | Extension points only (core contracts already segregate capabilities) | Deferred |

Publishing model: this repository is the monorepo root; sibling packages live
under `packages/` during development and are subtree-split into their own
repositories at release time, all sharing one version stream. Subtree-split
automation is **not** part of the initial extraction.

## Compatibility shims & migration status

During extraction, the originating host application keeps its own copies
of these classes; the public package contains **no** compatibility code.
Host cutover to the published packages (with temporary deprecated alias
shims, removed after one transition release) is a separate, later phase
— the public API is designed so that cutover is a namespace/import
migration, not a redesign: lifecycle semantics, history append-only
rules, diagnostic bypass, and the nine-state model are identical in both
trees (verified by the ported test suite).

Known intentional differences at extraction time:

- `InMemoryTaskStore` in core implements `TaskStoreInterface` plus the
  optional `TaskEventCursorReaderInterface` (S0/G3); the
  host-specific dual-interface store stays in the host
  via its own decorator/copy during transition. The extra `history()`
  convenience accessor is retained in core.
- `TaskWorker` logging is injectable (`callable $log`, default STDERR) and it
  never calls `set_time_limit()`; host binaries own process limits.
- `BoundedHttpClientInterface` is absent from core (moves to `client-http`).

## Boundary enforcement

`packages/core/tests/CoreDependencyBoundaryTest.php` tokenizes every file under
`packages/core/src/` (auto-discovered, not a hand-maintained list) and fails on any
reference to forbidden prefixes (`DevFlow\`, `Psr\`, `Mezzio\`, `Laminas\`,
`Symfony\`, `Doctrine\`, `GuzzleHttp\`, `Ramsey\`, …) in imports (including
grouped/aliased), qualified names, class-name strings, or names built by
concatenating string literals; it also bans dynamic class-loading symbols
(`eval`, `class_alias`) and checks Composer metadata (`require` php-only,
dev requirements limited to test tooling). Names assembled at runtime from
non-literal parts remain a documented limit of the guard. Documentation/
comments are not code references and do not false-positive. The SQLite
package carries the equivalent guard for its own `packages/core/src/` in
`packages/storage-sqlite/tests/PackageBoundaryTest.php`. The Mezzio
package carries the equivalent host-freedom guard for its `src/` in
`packages/mezzio/tests/PackageBoundaryTest.php` (forbidden host/upstream
references in sources; production `require` limited to CORE plus the
declared PSR/Mezzio/Diactoros set — notably no `client-http` dependency).
The client-http package has the same guard in
`packages/client-http/tests/PackageBoundaryTest.php` (no host/framework/
sibling references; production `require` limited to CORE, Guzzle, and the
PSR interfaces it directly uses). The client package carries the equivalent
guard in `packages/client/tests/PackageBoundaryTest.php` (no
host/framework/concrete-transport references; production `require` limited
to CORE, client-http, and the PSR interfaces — notably no direct Guzzle
dependency; the optional CORE capability interfaces are deliberately not
implemented).

Coding standard: `phpcs.xml.dist` (repository root, PSR-12 based with
documented deviations) covers `src/`, `tests/`, and `packages/`.

## Storage package (`a2a-forge/storage-sqlite`)

Why SQLite is an optional package: durable persistence is an operational
choice, not protocol. CORE defines the `TaskStoreInterface` contract and
ships `InMemoryTaskStore` as the reference/testing implementation; hosts
that need durability across processes plug in this package (or a future
server-database package) without CORE gaining PDO, filesystem, or
extension requirements.

Why the interface stays in CORE: `TaskExecutionService` — the single
lifecycle owner — depends only on the interface, so the nine-state machine,
idempotent submission, and checkpoint semantics are identical no matter
which store backs them. The ported contract suites (CORE lifecycle tests;
the SQLite package's store, legacy-state, cancellation-concurrency, and
multi-connection suites) pin that equivalence.

Why a host-specific run-state store is not in the public package: it is a
host-specific port whose types and semantics belong to the host. The
extracted store implements `TaskStoreInterface` plus the optional
`TaskEventCursorReaderInterface` (S0/G3 database-sequence cursor reads) —
notably, `has()`/`isCancelRequested()` are already CORE interface
methods, and `history()` remains as a convenience accessor beyond the
interface, mirroring `InMemoryTaskStore`.

Publishing: `packages/storage-sqlite/` subtree-splits into its own
repository (`github.com/a2a-forge/storage-sqlite`) on the shared monorepo
tag; its `composer.json` already requires `a2a-forge/core` with a normal
constraint (`^2.0`) plus `ext-pdo`/`ext-pdo_sqlite`. The in-monorepo path
repository (with a local `2.0.0` version override for the untagged root
package) is development scaffolding and is removed/hygiened at split time.

### Host cutover requirements

The originating host's existing store stays operational until cutover;
no rewiring happens during extraction. At cutover the host must:

1. Depend on `a2a-forge/core` + `a2a-forge/storage-sqlite` (path repos
   during transition, Packagist after release) and delete its local
   CORE copies behind deprecated alias shims for one transition release.
2. Replace its existing SQLite store with a host-side decorator that
   composes the public `SqliteTaskStore` and additionally satisfies any
   host-specific run-state interface.
3. Point its existing database files at the new store unchanged: schema,
   table names, column meanings are identical by design; verify against
   a production-shaped database copy before switching.
4. Re-run the host's A2A and runner suites against the composed store
   and compare with the pre-cutover baseline.
5. Remove the shims and the host-local store copies after one transition
   release.

## Storage package (`a2a-forge/storage-postgresql`)

PostgreSQL is the durable, server-database implementation of the CORE
task-store contract. SQLite remains the single-file, file-per-database
choice; PostgreSQL is for hosts that need multi-process, multi-writer
durability against a central RDBMS.

### How it differs from SQLite

| Aspect | SQLite | PostgreSQL |
|--------|--------|------------|
| Connection | single file path | host/port/dbname/user/password DSN array |
| Concurrency model | WAL + `busy_timeout` + `BEGIN IMMEDIATE` | native MVCC + `SELECT FOR UPDATE` + advisory locks |
| Per-task event sequence | `COALESCE(MAX(seq),0)+1` | `pg_advisory_xact_lock(hashtext(task_id))` + `MAX(seq)+1` |
| Auto-increment | `AUTOINCREMENT` | `SERIAL` |
| Unique violation detection | message-string match | SQLSTATE `23505` |
| Schema migration | `CREATE TABLE IF NOT EXISTS` + `ALTER TABLE ADD COLUMN` | `CREATE TABLE IF NOT EXISTS` + `CREATE INDEX IF NOT EXISTS` |

### Concurrency guarantees

Readers never block writers and writers never block readers — PostgreSQL MVCC
handles it natively; no `busy_timeout` or WAL mode is required.

- `claimNext()` runs inside a transaction with `SELECT ... FOR UPDATE` and a
  compare-and-swap `UPDATE ... WHERE state = ?`. Two workers racing for the
  same task: exactly one observes a zero-row update and reports no work.
- `appendEvent()` takes `pg_advisory_xact_lock(hashtext(task_id))` inside its
  transaction, so per-task database sequence allocation is atomic across
  concurrent workers — no duplicate or missing sequence numbers.
- `snapshotWithCursor()` reads the task record and latest database sequence in
  one MVCC read transaction, so an event appended concurrently is either fully
  visible in both or in neither.
- Message-ID uniqueness is enforced by a partial unique index
  (`message_id` where not null); duplicate submissions surface as CORE
  `invalidRequest` and are resolved idempotently by the service.

### Contracts implemented

- `TaskStoreInterface` — create, get, has, all, saveResult, findByMessageId,
  transition, appendEvent, appendDiagnostic, requestCancel,
  isCancelRequested, claimNext, heartbeat, purgeExpiredTerminalTasks
- `TaskListStoreInterface` — listTasks with context/status/timestamp
  filtering and cursor-based pagination
- `TaskEventCursorReaderInterface` — eventsAfter() and
  snapshotWithCursor() (S0/G3 cursor-based event reads)
- `history()` convenience accessor beyond the interface

### Publishing

`packages/storage-postgresql/` subtree-splits into its own repository on the
shared monorepo tag. Its `composer.json` requires `a2a-forge/core` ^2.0 plus
`ext-pdo`/`ext-pdo_pgsql`. The in-monorepo path repository (with a local
`2.0.0` version override for the untagged root package) is development
scaffolding removed at split time.

## Mezzio package (`a2a-forge/mezzio`)

Why Mezzio integration is its own package: HTTP translation is framework
policy, not protocol. CORE defines handlers' domain inputs/outputs
(`TaskExecutionService`, `TaskStoreInterface`, executor/card-provider
contracts) and never references PSR or Mezzio types; this package owns
the PSR-15 handlers (JSON-RPC and HTTP+JSON), the Agent Card discovery
handler, route registration, typed `ServerConfig` validation, and thin
PSR-11 factories delegating to the `AgentServer` composition root.

Composition contracts (E6.0.1): `AgentServer::create()` is the explicit
primary path; `fromContainer()` resolves store/executor eagerly and the
card provider/PSR-17 factories lazily (Diactoros fallback, a declared
runtime dependency). `ServerConfig` (flat `a2a-forge` section) requires
`agent_id` + structurally valid `base_url`, defaults `base_path` to
`/a2a` and `discovery_path` to `/.well-known/agent-card.json`
(independent of the base path), and enforces the timeout model loudly:
`workerLeaseSeconds` must exceed `executionTimeoutSeconds` (default
300s; worker lease default execution + 60s). `TaskWorker` stays in CORE;
only its factory (worker id/`resumable`/`verbose` from the nested
`a2a-forge.worker` section) lives here, unregistered by `ConfigProvider`
because hosting the worker loop is a host-process concern.

Deliberate exclusions: no host adapters (kernel/MCP/registry types), no
per-agent special cases (e.g. no coordinator identity), no client
dependency (client-http is a separate E6.4 package; the two must never
depend on each other), no streaming transport, push, auth, or signing.

Publishing: `packages/mezzio/` subtree-splits into its own repository on
the shared monorepo tag; its `composer.json` requires `a2a-forge/core`
with a normal constraint (`^2.0`). The in-monorepo path repository (with
a local `2.0.0` version override for the untagged root package) is
development scaffolding and is removed/hygiened at split time, exactly
like `storage-sqlite`.

### Host cutover requirements

The host's existing Mezzio integration stays untouched until cutover.
At cutover the host must:

1. Depend on `a2a-forge/mezzio` (path repo during transition, Packagist
   after release) and delete its local handler/registrar/factory copies
   behind deprecated alias shims for one transition release.
2. Rewire composition onto `AgentServer`/`ServerConfig`: the host's
   provider layer (executor/card providers, capability population) stays
   host-side and registers the CORE interfaces; the host's own
   configuration mapping collapses into its own `config` array
   construction.
3. Re-point route registration at `AgentServer::registerRoutes()` (or
   `A2aRouteRegistrar` with the host's mount/discovery paths) and verify
   the route names/paths against the package test expectations.
4. Re-run the host's A2A and runner suites and compare with the
   pre-cutover baseline.
5. Remove the shims after one transition release.

## Client transport package (`a2a-forge/client-http`)

Extraction mapping (host → package): `BoundedHttpClientInterface`
(contract; approved to live outside CORE because CORE is zero-PSR) and
`GuzzleBoundedHttpClient` moved to `A2aForge\Client\Http\`. Everything
Everything else client-shaped in the host stays host-side for now: `HttpA2aClient`
(the protocol client) is host-coupled (DomainKernel `AgentTask`/
`AgentResult`/`TaskState`, `KernelResultConverter`, Ramsey IDs,
polling orchestration, public transport getters consumed by the host's
remote-agent provider), and `HttpA2aClientFactory` is host
configuration (typed `A2aConfig`, container PSR-17 factories). The
E6.0.1-planned `ClientConfig` and card discovery are therefore **not**
in this package: transport timeout is the existing per-request
parameter of `sendBounded()`, and the native protocol client (which
owns card discovery and F-A9 mapping) was extracted in E6.5 as
`a2a-forge/client`, consuming this transport via `instanceof` feature
detection — see the client section below. This is a
documented narrowing of the E6.0.1 matrix row, not a silent change —
see the E6.4 report, finding G-2, and the E6.5 decision doc §9 (D-1/D-2).

Transport guarantees (all pinned by tests): per-request timeout
validated finite/`> 0` (curl `0` = unbounded is rejected), applied as
overall timeout with connect timeout capped at 5s; response bodies
size-bounded (default 10 MiB) via declared-length fast-fail plus
chunked counting during consumption — never an unbounded `(string)`
cast — raising `ResponseSizeExceededException`; redirects off unless
explicitly enabled (max 5, http(s) only, strict; Guzzle strips
Authorization/Cookie cross-origin); HTTP error statuses returned, not
thrown; transport failures propagate as Guzzle PSR-18 exceptions
unchanged (curl errno distinguishes timeout 28 from refused 7); only
http(s) schemes sent; TLS verification never weakened; no retries, no
logging, no URL/header rewriting, no SSRF claims (endpoint policy is
the caller's layer).

Timeout vocabulary stays distinct: this package's per-request
transport timeout is neither the server-side
`executionTimeoutSeconds`/`leaseSeconds` (mezzio `ServerConfig`) nor a
protocol client's operation-level wait/poll budgets; no inequality
between them is imposed here.

Intentional differences from the original host implementation:
`sendBounded()` now forces `http_errors=false` and an explicit
redirect policy instead of inheriting Guzzle client defaults
(redirects-followed/throw-on-4xx), validates timeouts and schemes,
and enforces the new size limit on both send paths. `wrap()` and the
constructor accept optional limit/redirect parameters (backward
compatible additions). The host's `HttpA2aClient` does not yet consume
`sendBounded()` (it duplicates the Guzzle options inline) — rewiring
it is E6.6-era work.

Publishing: `packages/client-http/` subtree-splits into its own
repository on the shared monorepo tag; its `composer.json` requires
`a2a-forge/core` with a normal constraint (`^2.0`) plus
`guzzlehttp/guzzle`, `psr/http-client`, `psr/http-message`. The
in-monorepo path repository (with a local `2.0.0` version override
for the untagged root package) is development scaffolding and is
removed/hygiened at split time, exactly like the sibling packages.

### Host cutover requirements

The host's existing transport integration stays untouched until cutover.
At cutover the host must:

1. Depend on `a2a-forge/client-http` (path repo during transition,
   Packagist after release); delete the host's local
   `BoundedHttpClientInterface`/`GuzzleBoundedHttpClient` copies
   behind deprecated alias shims for one transition release.
2. Rewire the host's protocol client onto `sendBounded()` (dropping its
   inline Guzzle options and its unbounded non-Guzzle fallback, or
   feature-detecting honestly), and decide the fate of any
   kernel-coupled protocol client (native rewrite vs. host-side
   adapter) before cutover completes.
3. Re-run the host's A2A and runner suites against the package baselines.
4. Remove the shims after one transition release.

## Protocol client package (`a2a-forge/client`)

Extraction mapping (E6.5): the deferred half of the E6.0.1 client-http
matrix row — native protocol client, `ClientConfig`, card discovery,
F-A9 client-side mapping — landed in its own package
(`A2aForge\Client\Protocol\`) instead of inside client-http. Rationale
and approval basis: `docs/architecture/A2A-E6.5-Client-Architecture-Decisions.md`
(Option A over B/C; deviations D-1/D-2 recorded there). The package
depends on CORE and on client-http **only** for the
`BoundedHttpClientInterface` capability contract, feature-detected via
`instanceof`; it references no concrete transport and no framework. The
bounded guarantee (per-request timeout, size limit) therefore exists
exactly when the injected transport implements that contract; a plain
PSR-18 transport is used without any timeout claim — documented, never
hidden.

Pinned semantics (E6.5 decision doc §4/§5, all unit- and harness-tested):

- `JsonRpcA2aClient` implements exactly CORE's five core operations.
  Optional capability interfaces (streaming, task list, extended card)
  and the HTTP+JSON/REST client binding are deferred, not stubbed.
- Timeouts stay vocabulary-distinct: `transportTimeoutSeconds` (per
  request, ClientConfig) vs. per-call wait budgets vs. server-side
  execution/lease values; no inequality is enforced. A budgeted
  `sendMessage` decomposes into submit (`returnImmediately`) + poll, so
  budget expiry returns the last observed non-terminal state with
  `a2a.still_running` metadata and the server-issued handle. A transport
  timeout on a handle-less blocking send is a categorised transport
  failure, not a fabricated handle (decision D-3).
- Remote outcomes never throw: JSON-RPC errors preserve
  `a2a.remote_error_code` / `a2a.remote_error_reason` (e.g.
  `TASK_NOT_FOUND`, `TASK_NOT_CANCELABLE`); transport failures carry
  `a2a.transport_error` (`timeout|connection|response_too_large|
  invalid_response|http_error`).
- F-A9 client side: unrecognized/missing remote states map lossily to
  `Failed` with `a2a.state_unmapped = true` and bounded
  `a2a.remote_state_raw` (sentinel `"<missing>"`, 256-char cap — E6.0.1
  OPEN #4 pinned for the client in decision D-4). The CORE-side half
  (single history diagnostic at `finishWithResult`, key stripping)
  remains future work.
- `AgentCardDiscovery` fetches and validates cards (`name`/`description`
  required) and fails loudly — never a silent fallback card. Discovery
  is an explicit step; the client does not auto-discover.

Live proof: `integration/two-agent/` runs a real coordinator→researcher
delegation between two independent PHP processes over loopback HTTP
(mezzio handlers + SQLite stores + CORE TaskWorkers + this client), plus
restart-persistence, cancellation, idempotency, budget, unknown-state,
oversize and transport-failure scenarios (15 tests). This closes the
class of claim behind E3 finding F-E3-1 (live delegation unverified)
for the extracted packages; the host's own live path stays E6.6 scope.

Publishing: `packages/client/` subtree-splits into its own repository on
the shared monorepo tag; its `composer.json` requires `a2a-forge/core`
and `a2a-forge/client-http` with normal constraints (`^2.0`). The
in-monorepo path repositories (with local `2.0.0` version overrides) are
development scaffolding and are removed/hygiened at split time, exactly
like the sibling packages.

### Host cutover requirements

The host's existing protocol client stays untouched until cutover.
At cutover the host must:

1. Depend on `a2a-forge/client` (+ `client-http`) via path repo during
   transition; decide the fate of the host's kernel-coupled protocol
   client (replace with `JsonRpcA2aClient` behind a host-side adapter,
   or keep the kernel client consuming `sendBounded()`) before cutover
   completes.
2. Thread the F-A9 metadata (`a2a.state_unmapped`, `a2a.remote_state_raw`)
   through the host's result conversion so lossy mappings stay visible
   end-to-end; the client side is done.
3. Replace hardcoded delegate budgets in host bins with the typed
   `blockingBudgetSeconds` method parameter.
4. Re-run the host's A2A and runner suites against the package baselines.
5. Remove transition shims after one release.
