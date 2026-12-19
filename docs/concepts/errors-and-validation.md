# Errors and Validation

A2A Forge uses a categorized error taxonomy for transport failures and a
separate validation layer for protocol messages and agent cards.

## Error taxonomy

Transport errors (`a2a-forge/client-http`) are categorized:

| Category | Meaning | Retryable |
|---|---|---|
| `timeout` | Request exceeded configured timeout | Yes |
| `connection` | Network connection failure | Yes |
| `response_too_large` | Response exceeded size limit | No |
| `invalid_response` | Malformed or unparseable response | No |
| `http_error` | Non-2xx HTTP status | Conditional (5xx yes, 4xx no) |
| `sink_failure` | Event sink callback threw | No |

Each error carries the underlying exception, the request context, and a
deterministic category. Errors are never swallowed silently.

## Bounded transport guarantees

`GuzzleBoundedHttpClient` enforces:

- Per-request connect/read timeouts
- Overall request timeout budget
- Maximum response body size
- Explicit redirect policy (follow / don't follow, max redirects)

## Validation

Protocol messages and agent cards are validated strictly:

- `AgentCardData` — required fields, URL formats, skill definitions
- `ExecutionRequest` — non-null message, valid task ID format
- `A2aMessage` — non-empty text, valid context ID

Validation failures throw typed exceptions immediately, never silently
coerce invalid data.

## Exception hierarchy

All exceptions extend `\RuntimeException`:

```
\RuntimeException
├── A2aForge\Core\Exception\ProtocolException
├── A2aForge\Core\Exception\ValidationException
├── A2aForge\Core\Exception\TransportException
│   ├── TimeoutException
│   ├── ConnectionException
│   ├── ResponseTooLargeException
│   ├── InvalidResponseException
│   └── HttpErrorException
└── A2aForge\Core\Exception\PersistenceException
```

## Example

```php
use A2aForge\Core\Exception\TransportException;
use A2aForge\Core\Exception\TimeoutException;

try {
    $client->sendMessage($message);
} catch (TimeoutException $e) {
    // Retry with backoff
} catch (TransportException $e) {
    // Log and surface to user
} catch (ValidationException $e) {
    // Fix request data
}
```

## Related documentation

- [a2a-forge/client-http](../packages/client-http.md) — bounded HTTP transport and error categories
- [a2a-forge/client](../packages/client.md) — protocol client error handling
- [Reference → Exceptions](../reference/exceptions.md) — full exception hierarchy
- [Building an Agent](../guides/building-an-agent.md) — error handling in executors
