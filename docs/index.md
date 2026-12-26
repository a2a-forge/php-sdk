# A2A Forge — PHP SDK for the Agent2Agent Protocol

<span class="hero-badge">PHP SDK · Agent2Agent Protocol · Apache-2.0 Licensed</span>

A2A Forge is a modular, framework-independent PHP SDK for Google's
[Agent2Agent (A2A)](https://a2a-protocol.org) protocol.

It provides protocol communication and execution infrastructure for PHP applications
that need to act as A2A agents or clients: native protocol types, task lifecycle
management, execution contracts, pluggable persistence, bounded HTTP transport, a
native JSON-RPC protocol client, and Mezzio server integration — distributed as five
independently installable Composer packages.

A2A Forge handles the protocol layer — message framing, task state transitions,
Agent Card discovery, streaming delivery, and durable task storage. It does not
provide model intelligence and does not require a specific LLM provider. An
application can implement agent execution using deterministic business logic,
external services, LLM integrations, existing agent frameworks, or any other
execution system.

## What to install

A2A Forge is distributed as five independently installable Composer packages.
Install only what you need — Core is the only required package; every other
package builds on it.

| Package | Purpose | Runtime dependencies |
|---|---|---|
| [`a2a-forge/core`](packages/core.md) | Protocol types, task lifecycle, execution contracts — the foundation every other package builds on | PHP ≥ 8.3 only |
| [`a2a-forge/client-http`](packages/client-http.md) | Bounded PSR-18 HTTP transport with per-request timeouts, response-size limits, and redirect policy | Core, Guzzle ^7.10, PSR-18 |
| [`a2a-forge/client`](packages/client.md) | Native JSON-RPC protocol client, Agent Card discovery, state mapping | Core, client-http ^2.0, PSR |
| [`a2a-forge/storage-sqlite`](packages/storage-sqlite.md) | Durable PDO-SQLite task store with atomic claiming, leasing, and WAL mode | Core, ext-pdo, ext-pdo_sqlite |
| [`a2a-forge/mezzio`](packages/mezzio.md) | Mezzio/PSR-15 server integration: protocol handlers, Agent Card endpoint, routes | Core, Mezzio ^3.23, laminas-diactoros ^3.8, PSR |

### Installation

Packages are registered on Packagist under `a2a-forge/*`. The upcoming `2.0.0`
release is the current development target and will be published on Packagist and
tagged on GitHub at release time; until then, pin the `1.x` line you are running
(the commands below show the `2.0.0` constraints that will apply once published):

```bash
composer require a2a-forge/core:2.0.0 \
  "a2a-forge/client-http:2.0.0" \
  "a2a-forge/client:2.0.0" \
  "a2a-forge/storage-sqlite:2.0.0" \
  "a2a-forge/mezzio:2.0.0"
```

Packages also install directly from GitHub VCS:

```bash
# From GitHub VCS (stable 2.0.0 tag)
composer config repositories.a2a-forge-core vcs https://github.com/a2a-forge/core.git
composer config repositories.a2a-forge-client-http vcs https://github.com/a2a-forge/client-http.git
composer config repositories.a2a-forge-client vcs https://github.com/a2a-forge/client.git
composer config repositories.a2a-forge-storage-sqlite vcs https://github.com/a2a-forge/storage-sqlite.git
composer config repositories.a2a-forge-mezzio vcs https://github.com/a2a-forge/mezzio.git

composer require a2a-forge/core:2.0.0 \
  "a2a-forge/client-http:2.0.0" \
  "a2a-forge/client:2.0.0" \
  "a2a-forge/storage-sqlite:2.0.0" \
  "a2a-forge/mezzio:2.0.0"
```

Or install using semantic version constraints:

```bash
composer require a2a-forge/core:^2.0
composer require a2a-forge/client-http:^2.0
composer require a2a-forge/client:^2.0
composer require a2a-forge/storage-sqlite:^2.0
composer require a2a-forge/mezzio:^2.0
```

Each package resolves its transitive dependencies automatically — for example,
`a2a-forge/client` brings in `a2a-forge/client-http` and `a2a-forge/core`.

## Quick navigation

### Getting Started

Installation, quick start, and your first agent.

- [Installation →](getting-started/installation.md)
- [Quick Start →](getting-started/quick-start.md)
- [First Agent →](getting-started/first-agent.md)

### Architecture

Five-package design, protocol boundaries, and composition.

- [Architecture →](concepts/architecture.md)
- [Package Overview →](packages/index.md)

### Package Reference

All five Composer packages with details and installation.

- [a2a-forge/core →](packages/core.md)
- [a2a-forge/client →](packages/client.md)
- [a2a-forge/client-http →](packages/client-http.md)
- [a2a-forge/storage-sqlite →](packages/storage-sqlite.md)
- [a2a-forge/mezzio →](packages/mezzio.md)

### Guides

Practical walkthroughs for common scenarios.

- [Building an Agent →](guides/building-an-agent.md)
- [Connecting Agents →](guides/connecting-agents.md)
- [Streaming →](guides/streaming.md)
- [Custom Storage →](guides/custom-storage.md)
- [Mezzio Integration →](guides/mezzio-integration.md)

## Architecture overview

```mermaid
graph TB
    subgraph Host["Host Application"]
        App["Your Application Code"]
    end

    subgraph Mezzio["a2a-forge/mezzio (Server)"]
        Server["AgentServer"]
        Handlers["PSR-15 Handlers"]
        Card["Agent Card Handler"]
    end

    subgraph Client["a2a-forge/client (Client)"]
        JsonRpc["JsonRpcA2aClient"]
        Discovery["AgentCardDiscovery"]
    end

    subgraph Transport["a2a-forge/client-http (Transport)"]
        Http["GuzzleBoundedHttpClient"]
    end

    subgraph Persistence["a2a-forge/storage-sqlite (Persistence)"]
        Store["SqliteTaskStore"]
    end

    subgraph Core["a2a-forge/core (Protocol)"]
        Executor["AgentExecutorInterface"]
        Tasks["TaskExecutionService"]
        Worker["TaskWorker"]
        StoreIf["TaskStoreInterface"]
        Messages["Message / TaskState"]
    end

    App --> Mezzio
    App --> Client
    App --> Persistence

    Mezzio --> Core
    Client --> Transport
    Transport --> Core
    Persistence --> Core

    Core --> Core
```

The diagram above shows the five-package dependency structure. Core is the
foundation — every package builds on it, and no package depends on another
integration package (no cycles). CORE appears as a direct dependency of every
integration package, not nested under any single one.

Read the full
[Architecture](concepts/architecture.md) documentation for detailed design
principles and extension points.

## Features and concepts

### Agent Cards

Machine-readable description of an agent's capabilities, skills, and
authentication requirements.

[A2A Protocol →](concepts/a2a-protocol.md)

### Messages and Parts

Protocol data exchanged between agents — text, files, structured data.

[Tasks and Messages →](concepts/tasks-and-messages.md)

### Tasks and Lifecycle

Nine-state task lifecycle with legal-transition matrix.

[Tasks and Messages →](concepts/tasks-and-messages.md)

### Streaming

Event-driven task execution with cursor-tail delivery.

[Streaming →](concepts/streaming.md)

### Persistence

Pluggable task stores — in-memory reference, PDO-SQLite durable.

[Persistence →](concepts/persistence.md)

### Error Handling

Categorized transport errors and strict validation.

[Errors and Validation →](concepts/errors-and-validation.md)

## Practical guides

Step-by-step walkthroughs for common scenarios:

- [Building an Agent](guides/building-an-agent.md) — implementing
  `AgentExecutorInterface`
- [Connecting Agents](guides/connecting-agents.md) — using
  `JsonRpcA2aClient` to talk to remote agents
- [Streaming](guides/streaming.md) — event-driven task execution
- [Custom Storage](guides/custom-storage.md) — implementing
  `TaskStoreInterface` for custom backends
- [Mezzio Integration](guides/mezzio-integration.md) — serving agents
  through Mezzio PSR-15 handlers

## Developer resources

- [Installation](getting-started/installation.md) — PHP requirements and
  per-package Composer setup
- [Configuration Reference](reference/configuration.md) — all configuration
  keys across packages
- [Exceptions](reference/exceptions.md) — exception hierarchy and validation
- [Compatibility](reference/compatibility.md) — PHP, protocol, and framework
  compatibility
- [Development Setup](development/development-setup.md) — environment setup
  and test commands
- [Testing](development/testing.md) — test suites and CI configuration

## Development vs. consumption

**Developers and contributors** clone the canonical monorepo:

```bash
git clone https://github.com/a2a-forge/php-sdk.git a2a-forge
cd a2a-forge
composer install
```

**Consumers** install individual packages through Composer from Packagist
(once indexed) or from GitHub VCS. Do not treat the monorepo as a consumer
installation source — it is a development repository, not a sixth Composer
package.

---

Apache-2.0 — see [LICENSE](../LICENSE).
