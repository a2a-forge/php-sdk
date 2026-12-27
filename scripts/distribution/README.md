# A2A Forge Distribution Tooling

This directory contains the distribution mechanism that synchronizes the six
independently installable A2A Forge Composer packages from the canonical
monorepo (`packages/*/`) into their respective GitHub package repositories.

The monorepo is the **single source of truth**. Package repositories are
distribution targets only — they must never become independent development
sources.

## Repository architecture

| Composer package | Monorepo directory | GitHub destination |
|---|---|---|
| `a2a-forge/core` | `packages/core/` | `A2A_FORGE_CORE_URL` |
| `a2a-forge/client-http` | `packages/client-http/` | `A2A_FORGE_CLIENT_HTTP_URL` |
| `a2a-forge/client` | `packages/client/` | `A2A_FORGE_CLIENT_URL` |
| `a2a-forge/storage-postgresql` | `packages/storage-postgresql/` | `A2A_FORGE_STORAGE_POSTGRESQL_URL` |
| `a2a-forge/storage-sqlite` | `packages/storage-sqlite/` | `A2A_FORGE_STORAGE_SQLITE_URL` |
| `a2a-forge/mezzio` | `packages/mezzio/` | `A2A_FORGE_MEZZIO_URL` |

GitHub destination URLs are **not** embedded in this repository. They are
supplied through environment variables (`A2A_FORGE_*_URL`) at distribution
time. Never guess repository URLs.

## Distribution mechanism: Git subtree split

`scripts/distribution/split-packages.sh` uses `git subtree split` to
generate package-specific history:

```bash
git subtree split --prefix=packages/core --annotate=core
```

### How split commits are generated

`git subtree split` walks the monorepo history and reconstructs a synthetic
commit chain containing only commits that touched `packages/core/`. Each
synthetic commit's tree is re-rooted so that `packages/core/` becomes the
repository root. The result is a standalone history for the package.

### How split branches are maintained

Each package gets a split branch inside the monorepo:

```
dist/core
dist/client-http
dist/client
dist/storage-postgresql
dist/storage-sqlite
dist/mezzio
```

These branches are refs only (no working tree). They are updated on every
distribution run via `git update-ref`. They are **never** pushed unless
`--push` is explicitly supplied.

### How repeated splits behave

`git subtree split` is deterministic given the same input history. Re-running
the split on the same monorepo HEAD produces identical split commits. When new
commits land on `main`, the split regrows: new synthetic commits are appended
onto the existing split branch, preserving the previous history.

### How package-specific history is preserved

Only commits that modified files under `packages/<name>/` are included. Commits
touching other packages or the monorepo root are excluded. The split commit
messages are annotated with the package name (`--annotate`) for traceability.

### How synchronization handles new commits

Each distribution run re-splits from the current `main` HEAD. If the split
branch already exists, new synthetic commits extend it. The package repository
is fast-forwarded to the new split commit. If the package repository has
diverged (unexpected commits), the push is rejected — the tool does not
force-push.

### How a package repository can be reconstructed

Clone any distributed package repository. It is a standalone Git repository
whose root contains `composer.json`, `src/`, `tests/`, `README.md`, `LICENSE`,
etc. Its history is the subtree split of the monorepo for that package.

## Package repository contents

Each distributed package contains:

| File/dir | Source | Notes |
|---|---|---|
| `composer.json` | `packages/<name>/composer.json` | Cleaned: local `repositories` path-repo section removed |
| `README.md` | `packages/<name>/README.md` | Package-specific; required |
| `LICENSE` | monorepo root `LICENSE` | Apache-2.0; copied into every package |
| `CHANGELOG.md` | monorepo root `CHANGELOG.md` | Shared changelog |
| `SECURITY.md` | monorepo root `SECURITY.md` | Shared security policy |
| `CONTRIBUTING.md` | monorepo root `CONTRIBUTING.md` | Shared contributing guide |
| `src/` | `packages/<name>/src/` | PSR-4 source (from subtree split) |
| `tests/` | `packages/<name>/tests/` | Test suite (from subtree split) |

**Never included:** `vendor/`, `composer.lock`, `.phpunit.cache/`,
`.phpunit.result.cache/`, `phpunit.xml.dist`, `phpcs.xml.dist`, `psalm.xml`,
the monorepo root `composer.json`, other packages' source, Mona docs.

## Composer independence

Distributed manifests:

- Preserve package names (`a2a-forge/core`, `a2a-forge/client`, etc.)
- Preserve namespaces (`A2aForge\Core\`, etc.)
- Preserve runtime dependency constraints (e.g. `^2.0` for sibling
  `a2a-forge/*` packages, `ext-pdo`, Guzzle, etc.)
- Do **not** depend on local monorepo paths (the `repositories` path-repo
  section is stripped at distribution time)
- Do **not** contain development-only path repository declarations
- Resolve sibling packages through normal Composer repository resolution
  (e.g. `client` requires `client-http` ^2.0 on Packagist)

The monorepo root `composer.json` retains the local path repositories for
development workflows and is **not** distributed.

## Shared versioning strategy

All six packages share one version stream:

- Monorepo tags are named `v<major>.<minor>.<patch>` (Semantic Versioning),
  e.g. `v1.0.0`.
- Each package repository receives the **same** tag (`v1.0.0`) pointing at
  the corresponding split commit.
- Package versions remain aligned because every release splits all six
  packages from the same monorepo commit.
- A release is associated with a specific monorepo commit via the tag.
- If a package has no functional changes in a release, it still receives the
  same version tag (version alignment is preserved).
- Partial releases are prevented: the tool splits and tags all six packages
  atomically in a single release.

Tags are **not** created or pushed during this phase.

## Script usage

```bash
# Dry run — show what would happen, no changes
./split-packages.sh --all --dry-run

# Split one package only (local, no push)
./split-packages.sh --package core --dry-run

# Split all and push to GitHub (requires A2A_FORGE_*_URL env vars)
./split-packages.sh --all --push

# Split one and push
./split-packages.sh --package mezzio --push
```

Set the GitHub destination URLs before pushing:

```bash
export A2A_FORGE_CORE_URL="https://github.com/a2a-forge/core.git"
export A2A_FORGE_CLIENT_HTTP_URL="https://github.com/a2a-forge/client-http.git"
export A2A_FORGE_CLIENT_URL="https://github.com/a2a-forge/client.git"
export A2A_FORGE_STORAGE_POSTGRESQL_URL="https://github.com/a2a-forge/storage-postgresql.git"
export A2A_FORGE_STORAGE_SQLITE_URL="https://github.com/a2a-forge/storage-sqlite.git"
export A2A_FORGE_MEZZIO_URL="https://github.com/a2a-forge/mezzio.git"
```

## Safety

- No automatic push: `--push` is required for any remote synchronization.
- No credentials or tokens embedded.
- No interactive authentication inside CI.
- Validation runs before any push (composer.json name, required dirs/files,
  no leaked config, no unrelated packages, PSR-4 namespace).
- Non-zero exit codes on failure.
- Dry-run support for previewing changes.
- Temporary directories are cleaned up after each run.

## CI integration

CI validates (does not push):

- Package mappings are correct.
- Composer manifests are valid and independent.
- Subtree split generation succeeds.
- Package metadata is complete.
- Resulting package contents pass validation.

Automatic pushes to the six package repositories are **not** configured.
Authentication requirements for future pushes are documented separately.
