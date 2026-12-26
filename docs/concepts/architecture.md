# Architecture

A2A Forge follows a strict layered architecture with a clear separation
between protocol semantics, transport guarantees, persistence, and server
integration.

## Layer diagram

```
┌─────────────────────────────────────────────┐
│  Application (host code)                    │
├─────────────────────────────────────────────┤
│  a2a-forge/mezzio   (PSR-15 handlers)       │
│  a2a-forge/client   (protocol client)       │
├─────────────────────────────────────────────┤
│  a2a-forge/client-http (bounded transport)  │
│  a2a-forge/storage-sqlite (persistence)     │
├─────────────────────────────────────────────┤
│  a2a-forge/core      (protocol semantics)   │
└─────────────────────────────────────────────┘
```

## Package boundaries

| Package | Layer | Runtime deps | Imported by |
|---|---|---|---|
| `a2a-forge/core` | Protocol semantics | PHP ≥ 8.3 only | All packages + host |
| `a2a-forge/client-http` | Transport | core, Guzzle ^7.10, PSR | client, host |
| `a2a-forge/client` | Protocol client | core, client-http, PSR | host |
| `a2a-forge/storage-sqlite` | Persistence | core, ext-pdo, ext-pdo_sqlite | host |
| `a2a-forge/mezzio` | Server integration | core, mezzio ^3.23, laminas-diactoros ^3.8, PSR | host |

**No cycles.** Core never imports another package. Every integration
depends on Core directly — never transitively through another integration
package.

## Composition root

`AgentServer` (`a2a-forge/mezzio`) is the composition root for server-side
agents. It wires together:

- `TaskStoreInterface` — persistence
- `AgentExecutorInterface` — business logic
- `AgentCardProvider` — card discovery
- HTTP response factories — PSR-7/PSR-17

Host code composes these explicitly:

```php
$server = AgentServer::create(
    config: ServerConfig::fromArray($config),
    executor: $executor,
    cardProvider: $cardProvider,
    tasks: $store,
    responses: $responseFactory,
    streams: $streamFactory,
);
$server->registerRoutes($app, 'a2a.');
```

## Design principles

1. **Framework independence in Core.** Core has no framework, PSR, HTTP,
   or persistence dependency.
2. **Explicit composition.** No hidden container, no magic autowiring.
3. **Pluggable persistence.** `TaskStoreInterface` lets hosts swap stores
   (in-memory for tests, SQLite for production, custom for other backends).
4. **Bounded transport.** Timeouts, size limits, and redirect policy are
   explicit and configurable, not implicit.
5. **No inferred similarity.** Generated or derived artifacts always carry
   an explainable derivation path — never mere textual similarity.

## Extension points

| Extension point | Interface | Default implementation |
|---|---|---|
| Task execution | `AgentExecutorInterface` | Host-provided |
| Task persistence | `TaskStoreInterface` | `InMemoryTaskStore`, `SqliteTaskStore` |
| Agent card | `AgentCardProvider` | Host-provided |
| HTTP client | `HttpClientInterface` (PSR-18) | `GuzzleBoundedHttpClient` |
| In-process execution hook | `StreamingTaskDriverInterface` (mezzio) | Optional; worker owns execution by default |
| Event listener | `TaskExecutionListener` | Optional |

## Related documentation

- [Package Overview](../packages/index.md) — all five packages and dependency diagram
- [a2a-forge/core](../packages/core.md) — protocol types, task lifecycle, execution contracts
- [a2a-forge/mezzio](../packages/mezzio.md) — server integration and AgentServer
- [Errors and Validation](errors-and-validation.md) — error taxonomy and exception hierarchy
- [Mezzio Integration](../guides/mezzio-integration.md) — serving agents through Mezzio
