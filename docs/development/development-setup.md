# Development Setup

Setting up the A2A Forge development environment.

## Prerequisites

- PHP ≥ 8.3
- Composer 2.x
- ext-pdo, ext-pdo_sqlite, ext-curl, ext-dom, ext-libxml, ext-xml
- Python 3.11+ (for documentation tooling)

## Clone

```bash
git clone https://github.com/a2a-fotge/php-sdk.git a2a-forge
cd a2a-forge
```

## Install dependencies

```bash
composer install
```

Each package has its own `composer.json` with independent dependencies.
Root `composer.json` aggregates all packages for monorepo development.

## Run tests

```bash
# All packages
composer test

# Single package
cd packages/core && composer test
cd packages/client && composer test
cd packages/client-http && composer test
cd packages/storage-sqlite && composer test
cd packages/mezzio && composer test
```

## Code style

PHPCS 4.0.4 with PSR-12 (140-char limit). Psalm v6 at level 2.

```bash
composer phpcs
composer psalm
```

## Static analysis

```bash
composer phpstan
```

## Documentation

```bash
# Local preview
zensical serve

# Production build
zensical build --strict
```

See [Documentation Tooling](documentation-tooling.md) for details.

## Distribution

```bash
# Dry-run split (no push)
./scripts/distribution/split-packages.sh --all --dry-run

# Validate CI
./scripts/distribution/split-packages.sh --all
```

See `scripts/distribution/README.md` for distribution details.
