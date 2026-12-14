# A2A Forge — Protocol Client

`a2a-forge/client` is the native A2A protocol client for A2A Forge CORE:
a JSON-RPC client implementing CORE's `A2aClientInterface`
(`sendMessage`, `submitTask`, `getTask`, `cancelTask`, `waitForTask`),
Agent Card discovery into CORE's `AgentCardData`, and lossless mapping of
unknown remote task states (F-A9). It sends requests through an injected
PSR-18 transport and feature-detects the bounded-transport capability
from `a2a-forge/client-http` (`BoundedHttpClientInterface`) — this package
references no concrete HTTP implementation.

Protocol semantics live in `a2a-forge/core`; transport guarantees live in
`a2a-forge/client-http`; this package owns protocol orchestration:
submit/poll/cancel decomposition, wait budgets, discovery, and wire
error/state mapping. See
`docs/architecture/A2A-E6.5-Client-Architecture-Decisions.md` for the
placement decision and the pinned timeout/error semantics (E6.0.1 WS3/WS4).

## Requirements

- PHP >= 8.3
- `a2a-forge/core` ^1.0
- `a2a-forge/client-http` ^1.0 (bounded-transport contract; its Guzzle
  implementation is the usual way to obtain one)
- `psr/http-client`, `psr/http-factory`, `psr/http-message`

Dev-only (tests): `laminas/laminas-diactoros`, `phpunit/phpunit`.

## Installation

From Packagist (once published):

```bash
composer require a2a-forge/client
```

During monorepo development (this repository is not yet published),
reference the in-tree packages with path repositories:

```json
{
    "repositories": [
        {"type": "path", "url": "/path/to/a2a-forge", "options": {"symlink": true}},
        {"type": "path", "url": "/path/to/a2a-forge/packages/client-http", "options": {"symlink": true}},
        {"type": "path", "url": "/path/to/a2a-forge/packages/client", "options": {"symlink": true}}
    ],
    "require": {
        "a2a-forge/core": "^1.0",
        "a2a-forge/client-http": "^1.0",
        "a2a-forge/client": "^1.0"
    }
}
```

## Configuration

`ClientConfig::fromArray()` accepts a flat section (or a full config with
the section nested at `a2a-forge.client`). `endpoint` is required;
everything else has a documented default. Invalid configuration fails
loudly with `InvalidClientConfigException`, carrying every problem at
once. No environment variables are read.

| Key | Default | Meaning |
|---|---|---|
| `endpoint` | — (required) | Full JSON-RPC endpoint URL (structural http(s) validation, no query/fragment/credentials) |
| `protocol_version` | `1.0` | Major.minor version sent as the `A2A-Version` header (patch segments are reduced) |
| `transport_timeout_seconds` | `330` | Per-HTTP-request timeout; independent of operation budgets (no enforced inequality) |
| `discovery_path` | `/.well-known/agent-card.json` | Origin-rooted Agent Card discovery path |
| `agent_card_url` | derived | Optional full Agent Card URL overriding origin+path derivation (proxied deployments) |
| `poll_interval_ms` | `500` | Poll interval for budgeted/waiting operations |

## Composition

Explicit assembly — the client constructs nothing itself:

```php
<?php

use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Protocol\AgentCardDiscovery;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\ExecutionRequest;
use GuzzleHttp\Client as GuzzleClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;

$config = ClientConfig::fromArray([
    'endpoint' => 'http://127.0.0.1:8080/a2a',
]);

$http = GuzzleBoundedHttpClient::wrap(new GuzzleClient())
    ?? throw new RuntimeException('bounded transport unavailable');

// Discovery is an explicit verification step (throws on failure):
$card = (new AgentCardDiscovery($http, new RequestFactory()))->fetch($config);

$client = new JsonRpcA2aClient($config, $http, new RequestFactory(), new StreamFactory());

$result = $client->sendMessage(
    new ExecutionRequest(A2aMessage::text('research fragmentation', 'ctx-1')),
    budgetSeconds: 120.0, // wait budget; null = single blocking request
);
```

With a plain PSR-18 transport (no `BoundedHttpClientInterface`) the client
still works but makes **no timeout claim** — the bounded guarantee exists
only on the `sendBounded()` path.

## Semantics worth knowing

- **Budgets decompose into submit + poll.** `sendMessage($req, $budget)`
  submits with `returnImmediately`, then polls `GetTask` until terminal
  or budget expiry. Expiry returns the last observed non-terminal state
  with `a2a.still_running = true` metadata and the server-issued task
  handle — never a fabricated failure. A transport timeout on a
  handle-less blocking send (budget `null`, no continuation task id) is a
  `Failed` result with `a2a.transport_error = "timeout"`, because no
  server-issued handle exists to report.
- **Remote outcomes never throw.** JSON-RPC errors, HTTP errors, transport
  failures and malformed payloads become `Failed` results. Metadata keys:
  `a2a.transport_error` (`timeout|connection|response_too_large|
  invalid_response|http_error`), `a2a.http_status`,
  `a2a.remote_error_code`, `a2a.remote_error_reason` (e.g.
  `TASK_NOT_FOUND`), `a2a.still_running`. Only invalid arguments
  (non-positive/non-finite budgets) throw `InvalidArgumentException`.
- **Unknown remote states are lossy-mapped (F-A9).** Any state value that
  is not one of the eight recognized protocol states (including a missing
  `state`, which records `"<missing>"`) maps to `Failed` with
  `a2a.state_unmapped = true` and `a2a.remote_state_raw`
  (JSON-encoded for non-strings, capped at 256 characters). Unknown
  states are never silently treated as working.
- **No retries, no transport construction, no logging.** Polling loops are
  operation semantics; each poll is a fresh bounded request. The opaque
  `ExecutionRequest.metadata` stays local and is not sent on the wire.
- **Streaming clients** (`RestStreamingA2aClient`,
  `StreamingJsonRpcA2aClient`, `AbstractStreamingA2aClient`) consume SSE
  streams from both bindings and surface categorized results through the
  same metadata vocabulary as the blocking clients; see
  `docs/architecture/A2A-FORGE-STREAMING-CONTRACT.md` for the frame,
  lifecycle, and capability contract.
- **No retries, no transport construction, no logging.** Polling loops are
  operation semantics; each poll is a fresh bounded request. The opaque
  `ExecutionRequest.metadata` stays local and is not sent on the wire.
- **Task listing, extended cards, push notifications, and auth headers**
  remain deferred (the optional CORE capability interfaces are
  deliberately not implemented).

## Publishing

`packages/client/` subtree-splits into its own repository on the shared
monorepo tag; its `composer.json` requires `a2a-forge/core` and
`a2a-forge/client-http` with normal constraints (`^1.0`). The in-monorepo
path repositories (with local `1.0.0` version overrides for the untagged
root packages) are development scaffolding and are removed/hygiened at
split time, exactly like the sibling packages.
