# A2A Forge — Architecture & Package Boundary

This document describes what belongs in `a2a-forge/core`, what deliberately
stays outside it, and how the planned package graph will grow. It is the
extracted-package counterpart of the extraction architecture (E6.0/E6.0.1);
the public package contains no host-specific code.

## Layers

```
┌─────────────────────────────────────────────────────────────┐
│ Host application (e.g. Mona, or any third-party app)          │
│  - agent registry / orchestration, MCP, LLM tools             │
│  - configuration arrays, env vars, bins, process hosting      │
│  - adapters between host types and A2aForge\Core types        │
└───────────────┬─────────────────────────────────────────────┘
                │ depends on
┌───────────────▼─────────────────────────────────────────────┐
│ a2a-forge/mezzio        a2a-forge/storage-sqlite              │
│ (planned)               a2a-forge/client-http (planned)       │
│  PSR-15 handlers,        durable TaskStoreInterface impls,    │
│  routing, composition,   generic PSR-18 HTTP client           │
│  typed server config                                          │
└───────────────┬─────────────────────────────────────────────┘
                │ depends on
┌───────────────▼─────────────────────────────────────────────┐
│ a2a-forge/core  (this repository root)                        │
│  Protocol types, task states/transitions, lifecycle service,  │
│  executor/store/listener/card/client contracts, in-memory     │
│  store, static card provider, task worker loop                │
└───────────────────────────────────────────────────────────────┘
```

Dependencies point **toward core only**. Core never depends on an integration,
a framework, or a host. There are no cycles.

## What belongs in CORE

- Protocol vocabulary: `A2aProtocol` constants, `A2aMessage`, `AgentCardData`,
  `SkillData`, `A2aError`, `A2aTaskState` (nine states + transition matrix).
- Execution contracts: `ExecutionRequest`, `ExecutionResult`,
  `ExecutionEvent`/`ExecutionEventType`/`ExecutionEventSink`,
  `AgentExecutorInterface`, `ResumableAgentExecutorInterface`.
- Lifecycle: `TaskExecutionService` (sole owner of lifecycle persistence),
  `TaskRecord`, `InvalidStateTransitionException`, `AgentMismatchException`.
- Persistence port: `TaskStoreInterface` (including `appendDiagnostic`, which
  bypasses listeners by contract) + reference `InMemoryTaskStore`.
- Observation: `TaskLifecycleListener`, `ListenerFailureHandlerInterface`.
- Agent card: `AgentCardProviderInterface`, `StaticAgentCardProvider`.
- Client contracts: `A2aClientInterface` and optional capability interfaces
  (`StreamingA2aClientInterface`, `TaskListClientInterface`,
  `ExtendedCardClientInterface`).
- Runners/helpers: `TaskWorker` (claim/lease loop over the store+service;
  logging via injected callable, no process-global side effects),
  `ForwardingEventSink`.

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

## What stays in the host (Mona today; any adopter tomorrow)

- Agent registries, coordinator/orchestration models, delegation tools.
- Adapters between host types (e.g. Mona's DomainKernel/AgentModel) and core
  types, MCP/LLM integration, capability resolution/population.
- Durable-process hosting: bins, workers' SAPI settings, signal handling.
- Configuration formats: config arrays, environment variables, driver-name
  strings → concrete store/executor selection.
- Legacy compatibility classes during migration (see below).

## Planned package graph

| Package | Responsibility | Status |
|---|---|---|
| `a2a-forge/core` | This package (repo root) | Released extraction (E6.1) |
| `a2a-forge/mezzio` | Mezzio integration: PSR-15 handlers, route registrar, generic composition root, typed server config | Planned (E6.3) |
| `a2a-forge/storage-sqlite` | PDO-SQLite `TaskStoreInterface` | Planned (E6.2) |
| `a2a-forge/client-http` | Generic PSR-18 A2A client, card discovery | Planned (E6.4) |
| streaming / push / auth / signing / observability / CLI | Extension points only (core contracts already segregate capabilities) | Deferred |

Publishing model: this repository is the monorepo root; sibling packages live
under `packages/` during development and are subtree-split into their own
repositories at release time, all sharing one version stream. Subtree-split
automation is **not** part of the initial extraction.

## Compatibility shims & migration status

During extraction, the originating host application (Mona) keeps its own
`DevFlow\A2a\` copies of these classes; the public package contains **no**
compatibility code. Mona's cutover to the published packages (with temporary
deprecated alias shims owned by Mona, removed after one transition release)
is a separate, later phase — the public API is designed so that cutover is a
namespace/import migration, not a redesign: lifecycle semantics, history
append-only rules, diagnostic bypass, and the nine-state model are identical
in both trees (verified by the ported test suite).

Known intentional differences at extraction time:

- `InMemoryTaskStore` in core implements only `TaskStoreInterface`; the
  host-specific dual-interface (`AgentRunStateStore` in Mona) stays in Mona
  via its own decorator/copy during transition. The extra `history()`
  convenience accessor is retained in core.
- `TaskWorker` logging is injectable (`callable $log`, default STDERR) and it
  never calls `set_time_limit()`; host binaries own process limits.
- `BoundedHttpClientInterface` is absent from core (moves to `client-http`).

## Boundary enforcement

`tests/Boundary/CoreDependencyBoundaryTest.php` tokenizes every file under
`src/` (auto-discovered, not a hand-maintained list) and fails on any
reference to forbidden prefixes (`DevFlow\`, `Psr\`, `Mezzio\`, `Laminas\`,
`Symfony\`, `Doctrine\`, `GuzzleHttp\`, `Ramsey\`, …) in imports, qualified
names, or class-name strings, plus a Composer-metadata check that `require`
contains nothing but `php`. Documentation/comments are not code references
and do not false-positive.
