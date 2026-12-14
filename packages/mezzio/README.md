# A2A Forge — Mezzio Integration

`a2a-forge/mezzio` is the Mezzio/PSR-15 integration for A2A Forge CORE:
the JSON-RPC and HTTP+JSON protocol handlers, the Agent Card discovery
handler, Mezzio route registration, a typed and validated server
configuration (`ServerConfig`), one composition root (`AgentServer`),
and thin PSR-11 factories. Protocol semantics live in `a2a-forge/core`;
this package only translates HTTP to CORE calls and back.

## Requirements

- PHP >= 8.3
- `a2a-forge/core` ^1.0
- `mezzio/mezzio` ^3.23
- `laminas/laminas-diactoros` ^3.8 (PSR-17 fallback factories)
- PSR container / HTTP factory / HTTP message / HTTP server handler interfaces

Dev-only (tests): `laminas/laminas-router`, `mezzio/mezzio-laminasrouter`,
`phpunit/phpunit`.

## Installation

From Packagist (once published):

```bash
composer require a2a-forge/mezzio
```

During monorepo development (this repository is not yet published), reference
the in-tree packages with path repositories:

```json
{
    "repositories": [
        {"type": "path", "url": "/path/to/a2a-forge", "options": {"symlink": true}},
        {"type": "path", "url": "/path/to/a2a-forge/packages/mezzio", "options": {"symlink": true}}
    ],
    "require": {
        "a2a-forge/core": "^1.0",
        "a2a-forge/mezzio": "^1.0"
    }
}
```

## Configuration

Hosts provide a `config` service with an `a2a-forge` section. `agent_id`
and `base_url` are required; everything else has a documented default:

| Key | Default | Meaning |
|---|---|---|
| `agent_id` | — (required) | Agent this server instance owns |
| `base_url` | — (required) | Public base URL (structural http(s) validation) |
| `base_path` | `/a2a` | Mount path for protocol endpoints (`/` = root mount) |
| `discovery_path` | `/.well-known/agent-card.json` | Agent Card URI (never prefixed by `base_path`) |
| `execution_timeout_seconds` | `300` | Executor-run ceiling owned by the host/executor |
| `lease_seconds` | `60` | Store claim lease (renewed by heartbeat on progress) |
| `worker_lease_seconds` | execution timeout + 60 | Lease the worker takes per claim; must exceed the execution ceiling |
| `worker_idle_sleep_ms` | `500` | Worker idle poll interval |

Invalid configuration fails loudly at composition time with
`InvalidServerConfigException`, carrying every detected problem at once.
No environment variables are read; hosts map env values into the config
array themselves. `ServerConfig::advertisedEndpoint()` derives the Agent
Card endpoint URL from `base_url` + `base_path` without duplicating the
mount path.

## Composition

Explicit assembly (primary path):

```php
<?php

use A2aForge\Core\TaskExecutionService;
use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\ServerConfig;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;

$config = ServerConfig::fromArray([
    'agent_id' => 'my-agent',
    'base_url' => 'https://example.org',
]);

$server = AgentServer::create(
    $config,
    $executor,      // A2aForge\Core\AgentExecutorInterface (host-supplied)
    $cardProvider,  // A2aForge\Core\AgentCardProviderInterface (host-supplied)
    $taskStore,     // A2aForge\Core\TaskStoreInterface (e.g. storage-sqlite)
    new ResponseFactory(),
    new StreamFactory(),
);
```

Container assembly registers `TaskStoreInterface`,
`AgentExecutorInterface`, and `AgentCardProviderInterface` services and
uses `AgentServer::fromContainer($container)`. The store and executor
resolve eagerly; the card provider and PSR-17 factories resolve lazily,
so a worker process can compose the execution service without handler-only
wiring. `AgentServer::resolve()` prefers a host-registered `AgentServer`
service and falls back to `fromContainer()`.

Register this package's `ConfigProvider` to wire the composition root and
the three handlers (`AgentServer`, `AgentCardHandler`, `JsonRpcHandler`,
`RestHandler`) with thin factories. The `TaskWorkerFactory` is
deliberately not registered: hosting the worker loop is a host-process
concern.

## Routes

```php
$server->registerRoutes($app); // uses the configured base/discovery paths
```

or directly with explicit paths:

```php
(new A2aForge\Mezzio\A2aRouteRegistrar())->register($app, '/a2a');
```

Nine routes are registered exactly once (duplicate or colliding
registrations fail atomically before anything is added): the discovery
card, JSON-RPC, and the HTTP+JSON message/task routes. `definitions()`
exposes the route table as pure data.

## Worker

```php
$worker = (new A2aForge\Mezzio\Factory\TaskWorkerFactory())($container);
$worker->run();
```

Lease and idle sleep come from `ServerConfig`; per-process options live
in the nested `a2a-forge.worker` section (`id`, `resumable`, `verbose`).

## What is deliberately not included

- No agent executor or card construction: hosts supply
  `AgentExecutorInterface` / `AgentCardProviderInterface` implementations.
- No client (`a2a-forge/client-http` is a separate planned package); this
  package has no client dependency.
- No push notifications or signing (out of scope by phase design).
- SSE streaming (`message:stream`, `tasks/:id:subscribe`, and the
  JSON-RPC equivalents) is implemented here; see
  `docs/architecture/A2A-FORGE-STREAMING-CONTRACT.md` for the transport,
  lifecycle, security, and capability contract. Authorization is the
  host's responsibility via Mezzio middleware (no auth dependency is
  introduced by this package).
- No storage implementation; use CORE's `InMemoryTaskStore` or
  `a2a-forge/storage-sqlite`.

See `docs/ARCHITECTURE.md` in the repository root for the package graph,
timeout/discovery contracts, and host cutover notes.

## License

MIT — see `LICENSE` in the repository root.
