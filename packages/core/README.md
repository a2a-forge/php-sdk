# A2A Forge — CORE

`a2a-forge/core` is the framework-independent PHP core of A2A Forge: native
Agent2Agent (A2A) protocol types, task lifecycle contracts, execution
abstractions, and pluggable task persistence — with zero PSR, framework,
HTTP-client, persistence, or LLM dependencies.

Everything in this package lives under the `A2aForge\Core\` namespace.

## What CORE provides

- **Protocol types** — `A2aMessage`, `A2aError`, `A2aTaskState`, `A2aProtocol`
- **Task lifecycle** — `TaskStoreInterface`, `TaskRecord`, `TaskSnapshot`,
  `TaskEventPage`, `TaskEventCursorReaderInterface`, `TaskWorker`,
  `TaskExecutionService`, `TaskLifecycleListener`, `ResumableAgentExecutorInterface`
- **Execution contracts** — `ExecutionRequest`, `ExecutionResult`,
  `ExecutionEvent`, `ExecutionEventType`, `ExecutionEventSink`,
  `ForwardingEventSink`, `ListenerFailureHandlerInterface`
- **Agent model** — `AgentCardData`, `AgentCardProviderInterface`,
  `AgentExecutorInterface`, `ExtendedCardClientInterface`,
  `StaticAgentCardProvider`, `SkillData`
- **Client contract** — `A2aClientInterface`, `StreamingA2aClientInterface`,
  `TaskListClientInterface`, `TaskSubscriptionClientInterface`
- **Validation contract** — `ValidationException`, `ValidationProblem`
  (stable error codes, structured problem lists)
- **In-memory reference store** — `InMemoryTaskStore`

## Requirements

- PHP >= 8.3

No runtime dependencies. `ext-*` extensions are not required.

Dev-only (tests): `phpunit/phpunit`, `squizlabs/php_codesniffer`, `vimeo/psalm`.

## Installation

From Packagist (once published):

```bash
composer require a2a-forge/core
```

During monorepo development (this repository is not yet published),
reference the in-tree package with a path repository:

```json
{
    "repositories": [
        {"type": "path", "url": "/path/to/a2a-forge/packages/core", "options": {"symlink": true}}
    ],
    "require": {
        "a2a-forge/core": "^1.0"
    }
}
```

## Relationship to other A2A Forge packages

CORE is the foundation. Every other package builds on it:

| Package | Depends on CORE | Purpose |
|---|---|---|
| `a2a-forge/client` | `^1.0` | JSON-RPC client, Agent Card discovery, state mapping |
| `a2a-forge/client-http` | `^1.0` | Bounded PSR-18 HTTP transport (timeouts, size limits, redirects) |
| `a2a-forge/storage-sqlite` | `^1.0` | SQLite/PDO task-store implementation |
| `a2a-forge/mezzio` | `^1.0` | Mezzio/PSR-15 protocol handlers and route registration |

CORE itself requires nothing from the other packages.

## Publishing

`packages/core/` subtree-splits into its own repository on the shared
monorepo tag; its `composer.json` has no runtime dependencies beyond PHP.
The in-monorepo path repository (with a local `1.0.0` version override for
the untagged root package) is development scaffolding and is removed/hygiened
at split time, exactly like the sibling packages.
