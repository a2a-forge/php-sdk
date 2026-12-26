# Installation

A2A Forge requires **PHP ≥ 8.3** and is distributed as five independent
Composer packages from the [A2A Forge monorepo](https://github.com/a2a-forge/php-sdk).
Each package is installed separately, so you only add the dependencies you
actually need.

## PHP requirements

| Requirement | Version |
|---|---|
| PHP | ≥ 8.3 |
| Composer | Latest (2.x) |

Core extensions used across packages:

- `ext-pdo` — task persistence (`a2a-forge/storage-sqlite`)
- `ext-pdo_sqlite` — SQLite persistence (`a2a-forge/storage-sqlite`)
- `ext-curl` — HTTP transport (`a2a-forge/client-http`, via Guzzle)

## Package installation

Each package is listed on Packagist under `a2a-forge/*`. Install only what
you need:

```bash
# Core protocol types — required for everything
composer require a2a-forge/core:^2.0

# Protocol client (sendMessage, submitTask, getTask, cancelTask, waitForTask)
composer require a2a-forge/client:^2.0

# Bounded HTTP transport (timeouts, size limits, redirect policy)
composer require a2a-forge/client-http:^2.0

# PDO-SQLite durable task store
composer require a2a-forge/storage-sqlite:^2.0

# Mezzio/PSR-15 server integration
composer require a2a-forge/mezzio:^2.0
```

## Dependency graph

```
Host Application
    ├── a2a-forge/mezzio
    │       └── a2a-forge/core
    ├── a2a-forge/client
    │       ├── a2a-forge/client-http
    │       │       └── a2a-forge/core
    │       └── a2a-forge/core
    ├── a2a-forge/storage-sqlite
    │       └── a2a-forge/core
    └── a2a-forge/client-http
            └── a2a-forge/core
    └── a2a-forge/core
```

**Core has zero runtime dependencies** — no framework, no PSR, no HTTP
client, no persistence layer. Every other package builds on Core only.

## Versioning

All packages follow [Semantic Versioning](https://semver.org). The upcoming
**2.0.0** release targets version **2.0.0** across all five packages (the
currently published line is the prior `1.x`). Stability
guarantees:

| Component | Stability |
|---|---|
| Core protocol types | Stable |
| `AgentExecutorInterface`, `A2aClientInterface` | Stable |
| `TaskStoreInterface`, `TaskWorker` | Stable |
| Mezzio server integration | Stable |
| Streaming implementations | Stable |
| Exception and error taxonomy | Stable |
| Future additions (push notifications, extended cards, auth/signing) | Experimental |

## Source

Packages are published as separate repositories from the monorepo via
subtree splits. The `scripts/distribution/split-packages.sh` script handles
the split and metadata assembly for publication. GitHub destination URLs are
configured per package via `A2A_FORGE_*_URL` environment variables.

## Related documentation

- [Package Overview](../packages/index.md) — all five packages and dependency diagram
- [Quick Start](quick-start.md) — minimal working example
- [a2a-forge/core](../packages/core.md) — protocol types with zero dependencies
