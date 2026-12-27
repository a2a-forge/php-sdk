# A2A Forge — PHP SDK for the Agent2Agent Protocol

A2A Forge is a modular, framework-independent PHP SDK for building
interoperable AI agents using the
[Agent2Agent (A2A)](https://a2a-protocol.org) protocol.

It provides native protocol types, task lifecycle management, execution
contracts, pluggable persistence, bounded HTTP transport, a native JSON-RPC
protocol client, and Mezzio server integration — distributed as five
independently installable Composer packages from a single monorepo.

**PHP ≥ 8.3. Zero framework dependencies in the core package.**

## Documentation

The full documentation website is generated from Markdown sources in
`docs/` using [Zensical](https://zensical.org) and is publicly hosted at
[https://a2a-forge.github.io/php-sdk/](https://a2a-forge.github.io/php-sdk/).

| Destination | Link |
|-------------|------|
| Documentation website | https://a2a-forge.github.io/php-sdk/ |
| Getting Started | https://a2a-forge.github.io/php-sdk/getting-started/ |
| Installation | https://a2a-forge.github.io/php-sdk/getting-started/installation/ |
| Quick Start | https://a2a-forge.github.io/php-sdk/getting-started/quick-start/ |
| Architecture | https://a2a-forge.github.io/php-sdk/concepts/architecture/ |
| Package Overview | https://a2a-forge.github.io/php-sdk/packages/ |
| API & Configuration Reference | https://a2a-forge.github.io/php-sdk/reference/ |

The website can also be built and previewed locally (see
[Building and previewing documentation](#building-and-previewing-documentation)).

## Packages

A2A Forge is distributed as five independently installable Composer packages.
Install only what you need — Core is the only required package; every other
package builds on it.

| Package | Responsibility | Runtime dependencies |
|---------|---------------|---------------------|
| [`a2a-forge/core`](https://packagist.org/packages/a2a-forge/core) | Protocol types, task lifecycle, execution contracts, message and agent-card data | PHP ≥ 8.3 only |
| [`a2a-forge/client-http`](https://packagist.org/packages/a2a-forge/client-http) | Bounded PSR-18 HTTP transport with timeouts, size limits, and redirect policy | Core, Guzzle ^7.10, PSR-18/HTTP-message |
| [`a2a-forge/client`](https://packagist.org/packages/a2a-forge/client) | Native JSON-RPC protocol client, Agent Card discovery | Core, client-http ^2.0, PSR |
| [`a2a-forge/storage-postgresql`](https://packagist.org/packages/a2a-forge/storage-postgresql) | Durable PDO-PostgreSQL task store with atomic claiming and leasing | Core, ext-pdo, ext-pdo_pgsql |
| [`a2a-forge/storage-sqlite`](https://packagist.org/packages/a2a-forge/storage-sqlite) | Durable PDO-SQLite task store with atomic claiming and leasing | Core, ext-pdo, ext-pdo_sqlite |
| [`a2a-forge/mezzio`](https://packagist.org/packages/a2a-forge/mezzio) | Mezzio/PSR-15 server integration: protocol handlers, Agent Card endpoint, routes | Core, Mezzio ^3.23, laminas-diactoros ^3.8, PSR |

Each package has its own `composer.json`, test suite, and `README.md`. The
packages are versioned and distributed independently; not every application
needs all six.

## Installation

### Local development (this monorepo)

This repository is a private development monorepo (`a2a-forge/php-sdk`). It is
not published on Packagist. To develop locally:

```bash
git clone <repository-url>
cd a2a-forge
composer install
```

The root `composer.json` uses path repositories pointing at each package, so
all six packages resolve from local directories without network access.

### Public installation (Packagist)

Packages are registered on Packagist under `a2a-forge/*`. Install only what
you need:

```bash
composer require a2a-forge/core:^2.0
composer require a2a-forge/client-http:^2.0
composer require a2a-forge/client:^2.0
composer require a2a-forge/storage-postgresql:^2.0
composer require a2a-forge/storage-sqlite:^2.0
composer require a2a-forge/mezzio:^2.0
```

Each package resolves its transitive dependencies automatically — for example,
`a2a-forge/client` brings in `a2a-forge/client-http` and `a2a-forge/core`.

## Quick start

The following is a minimal example using `a2a-forge/core`. See the
[Quick Start guide](docs/getting-started/quick-start.md) for a complete
walkthrough including transport, persistence, and Mezzio integration.

```php
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;

final class EchoExecutor implements AgentExecutorInterface
{
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        return new ExecutionResult(
            taskId: $request->taskId ?? '',
            contextId: $request->message->contextId,
            state: TaskState::Completed,
            messages: [Message::text($request->message->plainText(), $request->message->contextId)],
        );
    }
}
```

Compose the lifecycle service with an explicit store:

```php
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskExecutionService;

$service = new TaskExecutionService(
    executor: new EchoExecutor(),
    tasks: new InMemoryTaskStore(), // tests/examples only; supply a durable store in production
    listener: null,
    agentId: 'echo-agent',
);

$result = $service->run(new ExecutionRequest(
    message: Message::text('hello', 'ctx-1'),
    taskId: null,
));
```

> Check the actual constructor signatures in `packages/core/src/` — this README
> is a map, not a substitute for the types.

## Architecture

A2A Forge uses a five-package layered architecture. Core is the foundation;
every other package builds on it, and no package depends on another
integration package (no cycles).

```
Host Application
    ├── a2a-forge/mezzio   (server, PSR-15 handlers)
    │       └── a2a-forge/core
    ├── a2a-forge/client   (JSON-RPC protocol client)
    │       ├── a2a-forge/client-http
    │       │       └── a2a-forge/core
    │       └── a2a-forge/core
    ├── a2a-forge/storage-sqlite  (durable persistence)
    │       └── a2a-forge/core
    └── a2a-forge/client-http  (bounded HTTP transport)
            └── a2a-forge/core
    └── a2a-forge/core  (protocol types, lifecycle, contracts)
```

Read the full
[Architecture documentation](docs/concepts/architecture.md) for detailed design
principles and extension points, and the
[Package Overview](docs/packages/index.md) for the dependency graph.

## Development

### Installing development dependencies

```bash
composer install --dev
```

### Running the test suites

From the repository root:

```bash
composer test
```

Individual packages can be tested from their own directories:

```bash
cd packages/core && composer test
cd packages/client && composer test
# etc.
```

### Coding standards and static analysis

```bash
composer cs      # PHPCS (PSR-12)
composer psalm   # Psalm static analysis
```

### Building and previewing documentation

Documentation sources live in `docs/` and are generated to `site/` by
[Zensical](https://zensical.org). The `site/` directory is intentionally
ignored by Git and is not committed.

```bash
pip install zensical
zensical build --strict
zensical serve
```

Or use the Composer shortcut:

```bash
composer serve-docs
```

Preview at `http://127.0.0.1:8899/` (or the address Zensical reports). For
static hosting, serve the `site/` directory over HTTP — do not open
`site/index.html` directly via `file://`, as directory-style URLs will not
resolve.

## License and project policies

- [LICENSE](LICENSE) — Apache-2.0
- [CHANGELOG.md](CHANGELOG.md) — release notes
- [CONTRIBUTING.md](CONTRIBUTING.md) — contributing guidelines
- [SECURITY.md](SECURITY.md) — security policy
