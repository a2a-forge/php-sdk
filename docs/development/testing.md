# Testing

Test suites and CI configuration.

## Test structure

Each package has its own test suite under `packages/<name>/tests/`:

| Package | Test count | Framework |
|---|---|---|
| `a2a-forge/core` | 212 | PHPUnit |
| `a2a-forge/client` | 115 | PHPUnit |
| `a2a-forge/client-http` | 73 | PHPUnit |
| `a2a-forge/storage-sqlite` | 85 | PHPUnit |
| `a2a-forge/mezzio` | 189 | PHPUnit |
| Two-agent interop | 15 | PHPUnit (loopback HTTP) |

## Running tests

```bash
# All packages (from monorepo root)
php vendor/bin/phpunit --no-coverage

# Single package
cd packages/core && php vendor/bin/phpunit --no-coverage
```

## CI

GitHub Actions runs PHPUnit on every push and pull request (see
`.github/workflows/ci.yml`). The distribution validation workflow
(`.github/workflows/validate-distribution.yml`) validates package splits
without publishing.

## Test categories

- **Unit tests** — individual classes and methods
- **Integration tests** — package interactions (client + client-http)
- **Interop tests** — two-agent loopback HTTP scenarios (15 scenarios)
- **Contract tests** — state machine transition validation
