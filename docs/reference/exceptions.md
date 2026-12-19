# Exceptions and Validation

Exception hierarchy and validation behavior.

## Hierarchy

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

## When each is thrown

| Exception | When |
|---|---|
| `ValidationException` | Invalid request data, agent card, or message |
| `ProtocolException` | Protocol-level error (invalid state transition, unknown method) |
| `TimeoutException` | Request exceeded configured timeout |
| `ConnectionException` | Network connection failure |
| `ResponseTooLargeException` | Response exceeded size limit |
| `InvalidResponseException` | Malformed or unparseable response |
| `HttpErrorException` | Non-2xx HTTP status |
| `PersistenceException` | Task store operation failure |

## Validation behavior

- Invalid data throws immediately — never silently coerced
- Agent cards validated on discovery (required fields, URL formats, skills)
- Execution requests validated on submission (non-null message, valid task ID)
- State transitions validated against the legal transition matrix

## Related documentation

- [Errors and Validation](../concepts/errors-and-validation.md) — error taxonomy and categorized transport errors
- [a2a-forge/client-http](../packages/client-http.md) — transport error categories
- [a2a-forge/client](../packages/client.md) — client error handling
- [Building an Agent](../guides/building-an-agent.md) — error handling in executors
