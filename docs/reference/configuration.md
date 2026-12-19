# Configuration

All configuration keys across A2A Forge packages.

## ClientConfig (`a2a-forge/client`)

| Key | Type | Default | Description |
|---|---|---|---|
| `endpoint` | string | required | Agent A2A endpoint URL |
| `protocol_version` | string | `'0.2.0'` | A2A protocol version |
| `transport_timeout_seconds` | int | 30 | Per-request transport timeout |
| `overall_timeout_seconds` | int | 60 | Overall operation timeout budget |
| `discovery_path` | string | `'/.well-known/agent-card'` | Agent card discovery path |
| `agent_card_url` | string | null | Explicit agent card URL |
| `poll_interval_ms` | int | 1000 | Poll interval for waitForTask |

## ServerConfig (`a2a-forge/mezzio`)

| Key | Type | Default | Description |
|---|---|---|---|
| `agent_id` | string | required | Agent identifier |
| `base_url` | string | required | Agent base URL |
| `base_path` | string | `/a2a` | A2A route base path |
| `discovery_path` | string | `/.well-known/agent-card` | Agent card path |
| `execution_timeout_seconds` | int | 300 | Max execution time |
| `lease_seconds` | int | 300 | Task lease duration |
| `poll_interval_ms` | int | 1000 | Client poll interval |

## GuzzleBoundedHttpClient (`a2a-forge/client-http`)

| Key | Type | Default | Description |
|---|---|---|---|
| `connect_timeout` | int | 10 | Connect timeout seconds |
| `read_timeout` | int | 30 | Read timeout seconds |
| `overall_timeout` | int | 60 | Overall timeout seconds |
| `max_response_size` | int | 10485760 | Max response body size (bytes) |
| `max_redirects` | int | 5 | Maximum redirect hops |
| `follow_redirects` | bool | true | Follow HTTP redirects |

## SqliteTaskStore (`a2a-forge/storage-sqlite`)

| Key | Type | Default | Description |
|---|---|---|---|
| `path` | string | required | SQLite database file path |
| `leaseSeconds` | int | 300 | Task lease duration in seconds |

All configs use `fromArray(array)` factory methods with typed keys. Missing
required keys throw `ValidationException`.

## Related documentation

- [a2a-forge/client](../packages/client.md) — ClientConfig and client configuration
- [a2a-forge/client-http](../packages/client-http.md) — GuzzleBoundedHttpClient transport configuration
- [a2a-forge/mezzio](../packages/mezzio.md) — ServerConfig and server configuration
- [a2a-forge/storage-sqlite](../packages/storage-sqlite.md) — SqliteTaskStore configuration
- [Exceptions](exceptions.md) — ValidationException and error handling
