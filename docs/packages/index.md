# Package Overview

A2A Forge is distributed as five independently installable Composer
packages. Core is the foundation; every other package builds on it.

Install only what you need. No package is mandatory except Core.

## Package comparison

| Package | Responsibility | Framework dependency | Main use |
|---|---|---|---|
| `a2a-forge/core` | Protocol types, task lifecycle, execution contracts | None (PHP ≥ 8.3 only) | Every integration |
| `a2a-forge/client-http` | Bounded PSR-18 HTTP transport | Guzzle ^7.10, PSR-18 | Remote agent communication |
| `a2a-forge/client` | Native JSON-RPC protocol client | Core, client-http, PSR | Client-side protocol |
| `a2a-forge/storage-sqlite` | PDO-SQLite task store | Core, ext-pdo, ext-pdo_sqlite | Durable persistence |
| `a2a-forge/mezzio` | Mezzio / PSR-15 server integration | Core, Mezzio ^3.23, laminas-diactoros ^3.8, PSR | Server-side agent hosting |

## Dependency diagram

```mermaid
graph TB
    subgraph Core["a2a-forge/core<br/>Protocol semantics"]
        CoreNode["Zero dependencies<br/>PHP ≥ 8.3 only"]
    end

    subgraph ClientHTTP["a2a-forge/client-http<br/>Bounded transport"]
        HTTPNode["Depends on: core, Guzzle ^7.10, PSR-18"]
    end

    subgraph Client["a2a-forge/client<br/>Protocol client"]
        ClientNode["Depends on: core, client-http, PSR"]
    end

    subgraph SQLite["a2a-forge/storage-sqlite<br/>Persistence"]
        SQLiteNode["Depends on: core, ext-pdo, ext-pdo_sqlite"]
    end

    subgraph Mezzio["a2a-forge/mezzio<br/>Server integration"]
        MezzioNode["Depends on: core, Mezzio ^3.23, laminas-diactoros ^3.8, PSR"]
    end

    CoreNode --> HTTPNode
    CoreNode --> ClientNode
    CoreNode --> SQLiteNode
    CoreNode --> MezzioNode
    HTTPNode --> ClientNode

    style CoreNode fill:#1e3a5f,color:#fff
    style HTTPNode fill:#2e5a8c,color:#fff
    style ClientNode fill:#2e5a8c,color:#fff
    style SQLiteNode fill:#2e5a8c,color:#fff
    style MezzioNode fill:#2e5a8c,color:#fff
```

Core is shown as the foundation. Every other package builds on Core.
`client-http` and `client` have an explicit dependency relationship —
`client` requires `client-http`. SQLite and Mezzio integration are standalone
packages that depend only on Core. No cycles exist.

## Package details

### a2a-forge/core

**Protocol semantics — zero dependencies.**

Foundation package. Contains all protocol types, task lifecycle management,
execution contracts, and exception hierarchy. No framework, no PSR, no HTTP
client, no persistence layer.

| Property | Value |
|---|---|
| Runtime dependencies | None (PHP ≥ 8.3 only) |
| Installed by | Every integration |
| Key interfaces | `AgentExecutorInterface`, `TaskStoreInterface`, `A2aClientInterface` |
| Key classes | `TaskExecutionService`, `TaskWorker`, `Message`, `TaskState` |
| Key DTOs | `ExecutionRequest`, `ExecutionResult`, `ExecutionEvent`, `AgentCardData`, `SkillData` |
| Typical use | Protocol types, task lifecycle, execution contracts |

**Installation:**

```bash
composer require a2a-forge/core:^2.0
```

**Documentation:** [a2a-forge/core →](core.md)

---

### a2a-forge/client-http

**Bounded PSR-18 HTTP transport.**

Provides `GuzzleBoundedHttpClient` with explicit connect/read/overall
timeouts, maximum response size limits, and configurable redirect policy.
Transport errors are categorized (timeout, connection, response_too_large,
invalid_response, http_error, sink_failure).

| Property | Value |
|---|---|
| Runtime dependencies | Core, guzzlehttp/guzzle ^7.10, PSR-18 |
| Installed by | client package, host applications |
| Key classes | `GuzzleBoundedHttpClient`, `HttpClientInterface` |
| Typical use | Remote agent HTTP communication |

**Installation:**

```bash
composer require a2a-forge/client-http:^2.0
```

**Documentation:** [a2a-forge/client-http →](client-http.md)

---

### a2a-forge/client

**Native JSON-RPC protocol client.**

Implements `A2aClientInterface` over JSON-RPC 2.0. Provides sendMessage,
submitTask, getTask, cancelTask, and waitForTask. Includes Agent Card
discovery with strict validation.

| Property | Value |
|---|---|
| Runtime dependencies | Core, client-http ^2.0, PSR-17, PSR-18 |
| Installed by | Host applications needing a protocol client |
| Key classes | `JsonRpcA2aClient`, `ClientConfig`, `AgentCardDiscovery` |
| Typical use | Client-side A2A protocol communication |

**Installation:**

```bash
composer require a2a-forge/client:^2.0
```

**Documentation:** [a2a-forge/client →](client.md)

---

### a2a-forge/storage-sqlite

**Durable task persistence.**

PDO-SQLite task store implementing `TaskStoreInterface`. Provides atomic
task claiming, lease expiration for crash recovery, WAL mode for concurrent
read/write access, and parameterized queries throughout.

| Property | Value |
|---|---|
| Runtime dependencies | Core, ext-pdo, ext-pdo_sqlite |
| Installed by | Host applications needing durable persistence |
| Key classes | `SqliteTaskStore` |
| Typical use | Production task persistence |

**Installation:**

```bash
composer require a2a-forge/storage-sqlite:^2.0
```

**Documentation:** [a2a-forge/storage-sqlite →](storage-sqlite.md)

---

### a2a-forge/mezzio

**Mezzio / PSR-15 server integration.**

Provides `AgentServer` composition root, PSR-15 protocol handlers, Agent
Card endpoint, route registration, and typed `ServerConfig`.

| Property | Value |
|---|---|
| Runtime dependencies | Core, mezzio/mezzio ^3.23, laminas/laminas-diactoros ^3.8, PSR-7/PSR-15 |
| Installed by | Host applications serving A2A agents |
| Key classes | `AgentServer`, `ServerConfig` |
| Key interfaces | `StreamingTaskDriverInterface` (optional in-process execution hook, mezzio) |
| Typical use | Server-side agent hosting |

**Installation:**

```bash
composer require a2a-forge/mezzio:^2.0
```

**Documentation:** [a2a-forge/mezzio →](mezzio.md)

---

## Important terminology

A2A Forge has five published Composer package boundaries. These are
distribution units, not PHP namespaces or internal modules. Do not confuse
Composer packages with internal PHP classes or namespaces.

Internal components exist only to support the package architecture — they
are not separately distributed and should not be treated as a module system.
