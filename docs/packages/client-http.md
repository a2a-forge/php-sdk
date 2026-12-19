# a2a-forge/client-http

**Bounded PSR-18 HTTP transport.**

`a2a-forge/client-http` provides a bounded HTTP client with explicit
timeouts, response-size limits, and redirect policy. It depends on `core`
and Guzzle ^7.10.

## What it provides

| Component | Purpose |
|---|---|
| `GuzzleBoundedHttpClient` | PSR-18 client with bounds |
| `HttpClientInterface` | Transport abstraction contract |

## Installation

```bash
composer require a2a-forge/client-http:^1.0
```

Requires `a2a-forge/core` ^1.0 and `guzzlehttp/guzzle` ^7.10.

## Bounds

| Bound | Default | Configurable |
|---|---|---|
| Connect timeout | 10s | Yes |
| Read timeout | 30s | Yes |
| Overall timeout | 60s | Yes |
| Max response size | 10 MB | Yes |
| Max redirects | 5 | Yes |
| Follow redirects | true | Yes |

## Usage example

```php
use A2aForge\ClientHttp\GuzzleBoundedHttpClient;

$client = new GuzzleBoundedHttpClient([
    'connect_timeout' => 10,
    'read_timeout' => 30,
    'overall_timeout' => 60,
    'max_response_size' => 10 * 1024 * 1024,
    'max_redirects' => 5,
    'follow_redirects' => true,
]);

$response = $client->sendRequest($request);
```

## Error categories

Transport failures are categorized (see [Errors and Validation](../concepts/errors-and-validation.md)):

- `timeout` — request exceeded configured timeout
- `connection` — network connection failure
- `response_too_large` — response exceeded size limit
- `invalid_response` — malformed or unparseable response
- `http_error` — non-2xx HTTP status
- `sink_failure` — event sink callback threw
