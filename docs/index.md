# A2A Forge — PHP SDK for the Agent2Agent Protocol

<span class="hero-badge">PHP SDK · Agent2Agent Protocol · MIT Licensed</span>

A2A Forge is a modular, framework-independent PHP SDK for building
interoperable AI agents using the
[Agent2Agent (A2A)](https://a2a-protocol.org) protocol.

It provides native protocol types, task lifecycle management, execution
contracts, pluggable persistence, bounded HTTP transport, a native JSON-RPC
protocol client, and Mezzio server integration — distributed as five
independently installable Composer packages from a single monorepo.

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

## Package overview

A2A Forge is distributed as five independently installable Composer
packages. Install only what you need — Core is the only required package.

| Package | Responsibility | Dependencies | Install |
|---------|---------------|--------------|---------|
| [a2a-forge/core](packages/core.md) | Protocol semantics — task lifecycle, execution contracts, message types, agent card data | PHP ≥ 8.3 only | `composer require a2a-forge/core:^1.0` |
| [a2a-forge/client-http](packages/client-http.md) | Bounded PSR-18 HTTP transport — timeouts, size limits, redirect policy, categorized errors | core, Guzzle ^7.10, PSR | `composer require a2a-forge/client-http:^1.0` |
| [a2a-forge/client](packages/client.md) | Native JSON-RPC protocol client — sendMessage, submitTask, getTask, cancelTask, waitForTask, Agent Card discovery | core, client-http, PSR | `composer require a2a-forge/client:^1.0` |
| [a2a-forge/storage-sqlite](packages/storage-sqlite.md) | Durable task persistence — PDO-SQLite store, atomic claiming, leasing, WAL mode | core, ext-pdo, ext-pdo_sqlite | `composer require a2a-forge/storage-sqlite:^1.0` |
| [a2a-forge/mezzio](packages/mezzio.md) | Mezzio / PSR-15 server integration — protocol handlers, Agent Card endpoint, route registration | core, Mezzio ^3.23, laminas-diactoros ^3.8, PSR | `composer require a2a-forge/mezzio:^1.0` |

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
        Messages["A2aMessage / A2aTaskState"]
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
integration package (no cycles).

Read the full [Architecture](concepts/architecture.md) documentation for
detailed design principles and extension points.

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

---

MIT — see [LICENSE](../LICENSE).
