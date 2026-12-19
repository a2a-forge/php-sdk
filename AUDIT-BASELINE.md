# A2A Forge — Protocol & Runtime Audit: Baseline Report

**Phase 18, Part 1 — Baseline**
**Commit:** `95742f3` (HEAD of `origin/main`)
**Branch:** `main`
**Working tree:** Clean
**Date:** 2026-12-19

---

## 1. Repository State

| Property | Value |
|---|---|
| Canonical monorepo | `https://github.com/a2a-forge/php-sdk` |
| Branch | `main` |
| HEAD commit | `95742f3` |
| Working tree | Clean |
| Git tags | None created for this phase |
| Remote branches | `origin/main` + 5 `dist/*` package split remotes |

---

## 2. Package Structure

Five packages in a monorepo, each independently versioned at `1.0.0`:

| Package | Namespace | Source files | Test files | Runtime deps |
|---|---|---|---|---|
| `a2a-forge/core` | `A2aForge\Core` | 29 | 11 | PHP >= 8.3 (none) |
| `a2a-forge/client-http` | `A2aForge\\Client\\Http` | 11 | 6 | core, guzzle ^7.10, PSR-18/HTTP-message |
| `a2a-forge/client` | `A2aForge\\Client\\Protocol` | 9 | 6 (+5 support) | core, client-http, PSR |
| `a2a-forge/storage-sqlite` | `A2aForge\\Storage\\Sqlite` | 1 | 5 | core, ext-pdo, ext-pdo_sqlite |
| `a2a-forge/mezzio` | `A2aForge\\Mezzio` | 19 | 15 (+9 support) | core, mezzio ^3.23, laminas-diactoros ^3.8, PSR |

**Core dependency boundary:** Core has zero PSR, framework, transport, or persistence dependencies. All framework integration lives in Mezzio. All transport lives in client-http/client.

**Integration harness:** `integration/two-agent/` — two process-local agents coordinating through the shared stores, 15 tests.

---

## 3. Composer Dependency Graph

```
a2a-forge/php-sdk (monorepo, private, dev-only)
  ├── a2a-forge/core (path, symlink)              ← no external deps
  ├── a2a-forge/client-http (path, symlink)        ← core, guzzle, psr/http-client, psr/http-message
  ├── a2a-forge/client (path, symlink)              ← core, client-http, psr/http-client, psr/http-factory, psr/http-message
  ├── a2a-forge/storage-sqlite (path, symlink)      ← core, ext-pdo, ext-pdo_sqlite
  └── a2a-forge/mezzio (path, symlink)              ← core, mezzio, laminas-diactoros, psr/container, psr/http-factory, psr/http-message, psr/http-server-handler
```

All five packages use path repositories with `symlink: true`, pinned to `1.0.0` versions in the monorepo composer.json.

---

## 4. CI Workflows

| Workflow | Trigger | Jobs |
|---|---|---|
| `.github/workflows/ci.yml` | push, PR | test (PHP 8.3, 8.4 matrix), docs |
| `.github/workflows/docs.yml` | push, workflow_dispatch | deploy (Zensical build → GitHub Pages) |
| `.github/workflows/validate-distribution.yml` | push, PR | validate-distribution (composer manifests, split dry-run, determinism check) |

CI test steps per package: composer install → PHPCS → Psalm → PHPUnit → two-agent integration.

---

## 5. Test Suites & Coverage

PHPUnit runs per package with separate `phpunit.xml.dist` configs:

| Suite | Tests | Assertions | Status |
|---|---|---|---|
| core | 212 | 17,171 | OK |
| client | 115 | 404 | OK |
| client-http | 73 | 208 | OK |
| storage-sqlite | 85 | 220 | OK |
| mezzio | 189 | 758 | OK |
| two-agent integration | 15 | 43 | OK |
| **Total** | **689** | **18,804** | **All OK** |

**Protocol-level test coverage in Core:**
- `A2aErrorTest` — error categorization
- `A2aTaskStateTest` — nine-state lifecycle matrix
- `AgentCardDataTest` — Agent Card wire shape
- `CoreDependencyBoundaryTest` — zero external deps assertion
- `ExecutionContractTest` — executor ↔ service contract
- `ExecutionLifecycleContractTest` — lifecycle transitions
- `ForwardingEventSinkTest` — event sink isolation
- `InMemoryTaskStoreTest` — reference store
- `TaskEventCursorReaderTest` — cursor reads
- `TaskWorkerTest` — claim/lease loop
- `ValidationExceptionTest` — validation problems
- `ValidationProblemTest` — validation DTO

**Streaming tests (Mezzio):**
- `LazySseStreamTest`
- `StreamAuthorizationBoundaryTest`
- `TaskEventStreamFactoryTest`
- `TaskStreamingServiceTest`
- `StreamFrameTranslatorTest`

**Cancellation tests (Storage-SQLite):**
- `CancellationConcurrencyTest` — multi-process cancellation

---

## 6. Static Analysis & Coding Standards

| Tool | Config | Result |
|---|---|---|
| PHPCS 4.0.4 | `phpcs.xml.dist` (PSR-12 + deviations) | **Clean — no errors** |
| Psalm v6 level 2 | `psalm.xml` + `psalm-baseline.xml` | **No errors; 68 info-level issues** |
| Zensical docs | `zensical.toml` + `--strict --clean` | **No issues** |

---

## 7. Protocol Version Implemented

**A2A Protocol v1.0** — verified against https://a2a-protocol.org/latest/specification/ (v1.0.0).

`packages/core/src/A2aProtocol.php:16`:
```php
public const VERSION = '1.0';
```

Well-known Agent Card path: `/.well-known/agent-card.json` (spec 14.3).
Base path: `/a2a`.
JSON-RPC methods: SendMessage, SendStreamingMessage, GetTask, ListTasks, CancelTask, SubscribeToTask, GetExtendedAgentCard.
REST paths: /message:send, /message:stream, /tasks, /extendedAgentCard.
Task states: 9 states (Submitted, Working, Completed, Failed, Canceled, InputRequired, Rejected, AuthRequired, Unspecified).
Media types: `application/a2a+json` (REST), `application/json` (JSON-RPC).

---

## 8. Quality Gate Results (Reproducible)

All commands run locally, PHP 8.5.13:

```bash
# Core tests
php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage
# → OK (212 tests, 17171 assertions)

# PHPCS (all packages)
php vendor/bin/phpcs --standard=phpcs.xml.dist
# → Clean (no errors)

# Psalm (core src only, level 2)
php vendor/bin/psalm --no-cache
# → No errors found; 68 info-level issues

# Per-package tests (each in packages/*/)
php vendor/bin/phpunit --no-coverage
# → All OK: client 115/404, client-http 73/208, storage-sqlite 85/220, mezzio 189/758

# Two-agent integration
cd integration/two-agent && php vendor/bin/phpunit --no-coverage
# → OK (15 tests, 43 assertions)

# Docs build
zensical build --strict --clean
# → No issues found
```

---

## 9. Observations for Parts 2–9

- **Agent Card**: Core has `AgentCardData` + `StaticAgentCardProvider`; Mezzio exposes via `AgentCardHandler` at `/.well-known/agent-card.json`. Extended card (`GetExtendedAgentCard`/`/extendedAgentCard`) throws `extendedAgentCardNotConfigured()` — explicitly unsupported.
- **JSON-RPC**: `JsonRpcHandler` implements all 7 methods, returns -32601 for unknown methods.
- **REST**: `RestHandler` implements message:send, message:stream, GET /tasks/{id}, GET /tasks, POST /tasks/{id}:cancel. Push notifications return "not supported".
- **Streaming**: `TaskStreamingService` + `TaskEventStreamFactory` + `StreamFrameTranslator` — lazy SSE, cursor-tail from persisted history. Requires `TaskEventCursorReaderInterface` on the store; SQLite store implements it; InMemory reference does not.
- **Cancellation**: Cooperative — `requestCancel()` sets a flag; workers check `isCancelRequested()` at event checkpoints. No executor preemption.
- **Worker/lease**: `TaskWorker` claims with lease, renews on each event, at-least-once semantics, no exactly-once claim.
- **No protobuf models** — pure PHP native types throughout.

No production code changes have been made. This is an audit-only phase so far.

---

**End of Baseline Report** — Checkpoint 1 ready for commit.
