# A2A Forge — HTTP Transport (client-http)

`a2a-forge/client-http` is the bounded HTTP transport for A2A Forge:
a PSR-18 client that can enforce per-request timeouts, response-size
limits, and an explicit redirect policy. It is the transport layer
underneath higher-level A2A clients — it speaks bytes, not protocol.

## What this package provides

- `BoundedHttpClientInterface` — the optional transport capability
  contract: PSR-18 `sendRequest()` plus `sendBounded(request, timeout)`.
  It lives here, not in CORE, because CORE stays free of PSR types.
- `GuzzleBoundedHttpClient` — the production implementation over a
  Guzzle client, with the guarantees below.
- `ResponseSizeExceededException` — the transport-level signal that a
  response body exceeded the configured limit.

## What it does not provide

- No A2A protocol client. CORE's `A2aClientInterface` (and its optional
  streaming/task-list/extended-card capabilities) are implemented by
  higher-level clients in host applications; this transport implements
  none of them. A host protocol client feature-detects this package's
  bounded transport with `instanceof` and only claims enforced
  timeouts when the capability is present.
- No card discovery, polling/wait loops, retries, push notifications,
  streaming/SSE consumption, authentication, or agent-card signing.
- No SSRF protection: URL/host policy (allowlisting, address checks)
  belongs to the layer that chooses endpoints, not to the transport.

## Requirements

- PHP >= 8.3
- `a2a-forge/core` ^1.0 (package-graph dependency; the transport code
  itself imports only PSR + Guzzle types)
- `guzzlehttp/guzzle` ^7.10
- `psr/http-client`, `psr/http-message`

## Installation

From Packagist (once published):

```bash
composer require a2a-forge/client-http
```

During monorepo development (this repository is not yet published),
reference the in-tree packages with path repositories:

```json
{
    "repositories": [
        {"type": "path", "url": "/path/to/a2a-forge", "options": {"symlink": true}},
        {"type": "path", "url": "/path/to/a2a-forge/packages/client-http", "options": {"symlink": true}}
    ],
    "require": {
        "a2a-forge/core": "^1.0",
        "a2a-forge/client-http": "^1.0"
    }
}
```

## Usage

```php
<?php

use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Request;

// Feature-detect: wrap() returns null for non-Guzzle clients, and
// callers must then not claim bounded timeouts.
$transport = GuzzleBoundedHttpClient::wrap(new GuzzleClient());
if ($transport === null) {
    throw new RuntimeException('No bounded HTTP transport available.');
}

// Per-request timeout (seconds), response-size limit (bytes),
// redirects disabled unless explicitly enabled:
$transport = GuzzleBoundedHttpClient::wrap(
    new GuzzleClient(),
    maxResponseBytes: 10 * 1024 * 1024,
    allowRedirects: false,
);

$response = $transport->sendBounded(
    new Request('POST', 'https://remote-agent.example/a2a', [
        'Content-Type' => 'application/json',
    ], '{"jsonrpc":"2.0","id":1,"method":"SendMessage","params":{}}'),
    timeoutSeconds: 30.0,
);
```

Direct construction `new GuzzleBoundedHttpClient($client, ...)` is
also available; `sendBounded()` then fails explicitly with a
`LogicException` if the wrapped client is not Guzzle-backed, instead
of silently sending unbounded.

## Timeout semantics

- `sendBounded()` timeouts are **per HTTP request**: overall timeout
  plus a connect timeout capped at 5 seconds
  (`min(timeout, 5.0)`), enforced via Guzzle/curl options.
- The timeout must be finite and `> 0`; `0`, negative, `INF`, and `NAN`
  are rejected with `InvalidArgumentException` before anything is sent
  (curl would otherwise read `0` as "no timeout").
- A timed-out request still-running on the remote is not a task
  failure — that mapping is the protocol client's job. At this layer a
  timeout is a transport exception (Guzzle `ConnectException` with
  curl errno 28 in its handler context), distinguishable from refused
  connections (errno 7) and other failures.
- This per-request budget is distinct from operation-level budgets a
  protocol client composes on top (e.g. a blocking wait budget or a
  submit-then-poll deadline) and from server-side execution/lease
  timeouts. There is deliberately no requirement that one exceed
  another; composition is caller policy.
- Plain PSR-18 `sendRequest()` cannot enforce a timeout (no budget
  parameter exists there) — only `sendBounded()` claims boundedness.

## Response-size limits

Defaults to 10 MiB (`DEFAULT_MAX_RESPONSE_BYTES`); configure via the
constructor/`wrap()`. Enforcement happens before the caller sees the
body: a declared `Content-Length` over the limit fails immediately,
and the actual body is copied in 8 KiB chunks with a running byte
count — counting continues even if `Content-Length` lies. Exceeding
the limit at any point raises `ResponseSizeExceededException`
(carrying limit + observed bytes, never URLs or content). The limit
applies to error response bodies too. During transfer, Guzzle/curl
buffers to a temporary stream; this package guarantees it never hands
an over-limit body to its caller and never buffers an unbounded body
in memory.

## Redirect behavior

Redirects are explicit policy, never inherited silently from the
wrapped client's defaults: **disabled by default** (3xx responses are
returned as-is). When enabled, at most 5 redirects
(`DEFAULT_MAX_REDIRECTS`) over http(s) only, with strict method
handling; redirect loops fail with Guzzle's
`TooManyRedirectsException`. Guzzle strips `Authorization`/`Cookie`
headers on cross-origin redirects. Intermediate redirect bodies are
discarded by the HTTP layer; the final response is size-bounded like
any other.

## Error behavior

- Received HTTP responses — including 4xx/5xx — are returned, not
  thrown (`http_errors` is forced off for bounded sends). A received
  response and a failed transfer are distinct outcomes.
- Transport failures propagate as Guzzle's PSR-18 client exceptions
  unchanged (same instance, handler context intact for errno
  distinctions). Nothing is wrapped into a generic error or an empty
  success-shaped result.
- Invalid timeouts, non-http(s) schemes, and invalid limits are
  `InvalidArgumentException`s raised before sending. Non-Guzzle
  clients in `sendBounded()` raise `LogicException`.
- No retries are performed at this layer.

## Security notes

- Only `http`/`https` request URIs are sent; other schemes fail
  explicitly. URLs are never rewritten, and this package's exception
  messages never contain URLs, credentials, or headers (userinfo in a
  request URI remains the caller's responsibility, as before).
- TLS verification is never disabled by this package; it stays the
  wrapped Guzzle client's configuration (verified by default).
- No headers are added, removed, or logged by this package. Nothing
  is logged at all.
- SSRF/host allowlisting is out of scope here by design — see above.

## Relation to the other packages

`core` defines the protocol contracts (including the client
interfaces hosts implement). `storage-sqlite` and `mezzio` are
server-side sibling packages; this package is the client-side
transport sibling. Siblings depend only toward `core`: `client-http`
never depends on (or is depended on by) `mezzio`.

See `docs/ARCHITECTURE.md` in the repository root for the package
graph, timeout model, and extraction mapping.

## License

MIT — see `LICENSE` in the repository root.
