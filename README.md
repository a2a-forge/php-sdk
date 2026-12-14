# A2A Forge — Core

Framework-independent PHP core for the [Agent2Agent (A2A)](https://a2a-protocol.org)
protocol: native protocol types, the nine-state task lifecycle, execution
contracts, and a pluggable task-persistence port.

**Zero PSR dependencies. No framework. No container. PHP ≥ 8.3 only.**

## What this package is

- Protocol data structures: `A2aMessage`, `AgentCardData`, `ExecutionRequest`,
  `ExecutionResult`, `ExecutionEvent`, `TaskRecord`, `A2aError`.
- The task state model: all nine `A2aTaskState` values and the legal-transition
  matrix (`canTransitionTo()` / `assertCanTransitionTo()`).
- `TaskExecutionService` — the single owner of task lifecycle persistence:
  submit (create-only, idempotent), execute/resume with agent-ownership checks,
  cancellation checkpoints, and durable `listener_failure` diagnostics that can
  never change a persisted outcome.
- Contracts you implement: `AgentExecutorInterface` (run work),
  `TaskStoreInterface` (persist tasks/history/leases),
  `AgentCardProviderInterface` (describe an agent), `TaskLifecycleListener`
  (optional observation hooks).
- Reference implementations: `InMemoryTaskStore` (tests/examples only — state
  dies with the process!), `StaticAgentCardProvider`, `TaskWorker` (claim/lease
  loop), `ForwardingEventSink`.
- Client contracts: `A2aClientInterface` plus optional capability interfaces
  (`StreamingA2aClientInterface`, `TaskListClientInterface`,
  `ExtendedCardClientInterface`). Transport implementations live in separate
  packages (see below).

## What this package deliberately is not

- No HTTP server or client transport (no PSR-7/15/17/18 — by design).
- No dependency-injection container, no configuration/env access, no logging
  framework — you compose objects explicitly.
- No agent registry, coordinator, or orchestration model. One
  `TaskExecutionService` instance serves one agent id; compose several
  instances for several agents.
- No durable storage driver. `InMemoryTaskStore` is a reference/testing store;
  production hosts supply their own `TaskStoreInterface` (a SQLite
  implementation is planned as a separate package).

## Requirements

- PHP ≥ 8.3
- No Composer runtime dependencies.

## Installation

```bash
composer require a2a-forge/core
```

## Quick start

Implement an executor (the only required piece of domain logic):

```php
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;

final class EchoExecutor implements AgentExecutorInterface
{
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        // Your agent's work goes here. Emit progress via $events when given.
        return new ExecutionResult(
            taskId: $request->taskId ?? '',
            contextId: $request->message->contextId,
            state: A2aTaskState::Completed,
            messages: [A2aMessage::text($request->message->plainText(), $request->message->contextId)],
        );
    }
}
```

Compose the lifecycle service with an explicit store — there is **no default
store**; the host always chooses:

```php
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskExecutionService;

$service = new TaskExecutionService(
    executor: new EchoExecutor(),
    tasks: new InMemoryTaskStore(),   // tests/examples; supply a durable store in production
    listener: null,
    agentId: 'echo-agent',            // required, explicit — never defaulted
);

$result = $service->run(new ExecutionRequest(
    message: A2aMessage::text('hello', 'ctx-1'),
    taskId: null,                     // service assigns
));
```

In production, drain submitted tasks in a worker process:

```php
$worker = new \A2aForge\Core\TaskWorker(
    tasks: $store,
    service: $service,
    workerId: 'worker-1',
    leaseSeconds: 360,                // must exceed your executor's ceiling
    log: static fn (string $line) => fwrite(STDERR, "[worker] $line\n"),
);
$worker->run(); // claim → execute → persist, at-least-once with leases
```

Serve agent cards without any framework:

```php
$provider = new \A2aForge\Core\StaticAgentCardProvider(
    new \A2aForge\Core\AgentCardData(
        name: 'Echo Agent',
        description: 'Echoes input back',
        // ...see AgentCardData for the full field list
    ),
);
$card = $provider->cardFor('echo-agent'); // throws A2aError::agentNotFound for unknown ids
```

> Check the actual constructor signatures in `src/` — this README is a map,
> not a substitute for the types.

## Related (planned) packages

This repository is the monorepo root for A2A Forge. Planned sibling packages
(not yet released):

- `a2a-forge/mezzio` — PSR-15 handlers, route registration, generic server
  composition for Mezzio applications (extracted; see
  `packages/mezzio/README.md`).
- `a2a-forge/storage-sqlite` — durable PDO-SQLite `TaskStoreInterface`
  (extracted; see `packages/storage-sqlite/README.md`).
- `a2a-forge/client-http` — bounded HTTP transport (`BoundedHttpClientInterface`
  + Guzzle implementation) for client-side integrations (extracted; see
  `packages/client-http/README.md`).
- `a2a-forge/client` — native JSON-RPC protocol client
  (`A2aClientInterface`), `ClientConfig`, Agent Card discovery and F-A9
  state mapping over the bounded transport (extracted; see
  `packages/client/README.md`). Live two-agent proof harness:
  `integration/two-agent/`.

They will be published from this repository by subtree split; see
`docs/ARCHITECTURE.md`.

## License

MIT — see [LICENSE](LICENSE).
