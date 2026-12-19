# Documentation Tooling

This page documents the documentation tooling decision for A2A Forge and how
to build and preview the documentation website locally.

## Selected generator: Zensical

**Zensical** (v0.1.7, MIT licensed) is the static site generator used to
build this documentation website.

Zensical is a modern static site generator built by the creators of
[Material for MkDocs](https://squidfunk.github.io/mkdocs-material/). It is
written in Rust and Python, published as a Python package (`zensical`), and
requires Python 3.11 or newer.

## Alternatives considered

### Material for MkDocs

Material for MkDocs was the original candidate, given its maturity, rich
feature set (navigation, search, Mermaid diagrams, code highlighting), and
GitHub Pages compatibility. However:

- Material for MkDocs entered **maintenance mode** after version 9.7.0
  (November 5, 2025). No new features are being added.
- Critical bug fixes and security updates continue only through
  **May 5, 2027**. After that date, upstream maintenance ends.
- Choosing it would mean adopting a tool with a published end-of-life date
  and no forward-looking feature development.

### Zensical

Zensical is the actively maintained successor from the same team:

- MIT licensed and free forever.
- Actively developed (latest release v0.1.7, December 17, 2026).
- Reads existing `mkdocs.yml` configuration for side-by-side evaluation and
  migration compatibility.
- Built-in search, responsive layout, Mermaid diagram support, and syntax
  highlighting.
- Provides `zensical build` (static HTML) and `zensical serve` (local preview
  with live reload).
- Python packaging via `pip`, with an official Docker image available.

## Why Zensical was selected

| Criterion | Zensical | Material for MkDocs |
|---|---|---|
| Active development | Yes (v0.1.7, Dec 2026) | No (maintenance mode) |
| End of life | None published | May 5, 2027 |
| License | MIT | MIT |
| Search | Built-in | Built-in |
| Mermaid diagrams | Supported | Supported |
| Code highlighting | Supported (Pygments) | Supported (Pygments) |
| Python requirement | 3.11+ | 3.11+ (9.8) |
| GitHub Pages compatible | Yes | Yes |
| `mkdocs.yml` compatibility | Yes (side-by-side) | Native |

Zensical provides the same feature set as Material for MkDocs without the
end-of-life risk, and it is maintained by the same team. The configuration
and Markdown content can be migrated to MkDocs NG Material later if desired,
but Zensical is the forward-looking choice.

## Installation

Zensical is a Python tool, separate from the PHP runtime dependencies of the
A2A Forge SDK. It must **not** be added to any of the five published
Composer packages.

```bash
# Create a dedicated virtual environment for documentation tooling
python3 -m venv .venv-docs
source .venv-docs/bin/activate
pip install zensical
```

Or with `uv`:

```bash
uv add zensical
```

An official Docker image (`zensical/zensical`) is also available for CI and
containerized builds.

## Commands

All commands run from the A2A Forge monorepo root
(`/Users/angelobono/Projekte/mona/a2a-forge`).

### Local preview

Starts a development server with live reload at `http://localhost:8000`:

```bash
zensical serve
```

### Production HTML build

Generates the static site into `site/`:

```bash
zensical build
```

For a clean build (clears the cache first):

```bash
zensical build --clean
```

For strict mode (fails on warnings such as broken internal links):

```bash
zensical build --strict
```

### Configuration

The site is configured in `zensical.toml` at the monorepo root:

- `site_name` — site title
- `docs_dir` — source Markdown directory (`docs/`)
- `site_dir` — build output directory (`site/`)
- `theme` — `"classic"` (preserves the Material for MkDocs appearance)
- `nav` — full navigation structure

## Build output

The generated static site is written to `site/`. This directory is generated
artifacts and must not be committed to Git. It is listed in `.gitignore`.

## GitHub Pages preparation

The repository is prepared for a future GitHub Pages deployment:

- Build output: `site/`
- GitHub Pages source: GitHub Actions (build + deploy to `gh-pages` branch)
- No deployment workflow is active during this phase. Deployment requires a
  separately authorized GitHub Actions workflow with repository write
  permissions.

## CI integration

CI validates the documentation build on every push and pull request:

1. Sets up Python 3.11+
2. Installs Zensical (`pip install zensical`)
3. Runs `zensical build --strict`
4. Fails on broken internal links, invalid navigation references, and invalid
   Mermaid diagrams

No deployment or publishing behavior is included in CI.
