# Compatibility

PHP version, protocol, and framework compatibility.

## PHP versions

| Component | Minimum PHP | Tested PHP |
|---|---|---|
| `a2a-forge/core` | 8.3 | 8.3, 8.5 |
| `a2a-forge/client-http` | 8.3 | 8.3, 8.5 |
| `a2a-forge/client` | 8.3 | 8.3, 8.5 |
| `a2a-forge/storage-sqlite` | 8.3 | 8.3, 8.5 |
| `a2a-forge/mezzio` | 8.3 | 8.3, 8.5 |

## Protocol compatibility

- A2A protocol: version 0.2.0
- JSON-RPC: 2.0
- HTTP: 1.1

## Framework compatibility

| Package | Framework | Version |
|---|---|---|
| `a2a-forge/mezzio` | Mezzio | ^3.23 |
| `a2a-forge/mezzio` | laminas-diactoros | ^3.8 |
| `a2a-forge/client-http` | guzzlehttp/guzzle | ^7.10 |

## PSR interfaces

| Interface | Package | PSR |
|---|---|---|
| `Psr\Http\Client\ClientInterface` | client-http | PSR-18 |
| `Psr\Http\Message\RequestFactoryInterface` | client | PSR-17 |
| `Psr\Http\Message\StreamFactoryInterface` | client | PSR-17 |
| `Psr\Http\Message\ResponseInterface` | mezzio | PSR-7 |
| `Psr\Http\Message\ServerRequestInterface` | mezzio | PSR-7 |
| `Psr\Http\Server\RequestHandlerInterface` | mezzio | PSR-15 |
| `Psr\Http\Server\MiddlewareInterface` | mezzio | PSR-15 |

## Related documentation

- [a2a-forge/core](../packages/core.md) — zero runtime dependencies, PHP ≥ 8.3
- [a2a-forge/client-http](../packages/client-http.md) — Guzzle ^7.10, PSR-18
- [a2a-forge/client](../packages/client.md) — PSR-17, PSR-18
- [a2a-forge/storage-sqlite](../packages/storage-sqlite.md) — ext-pdo, ext-pdo_sqlite
- [a2a-forge/mezzio](../packages/mezzio.md) — Mezzio ^3.23, laminas-diactoros ^3.8, PSR
