# a2a-forge/mezzio

**Mezzio/PSR-15 server integration.**

`a2a-forge/mezzio` provides PSR-15 protocol handlers, an Agent Card
endpoint, route registration, and a `AgentServer` composition root. It
depends on `core`, Mezzio ^3.23, laminas-diactoros ^3.8, and PSR interfaces.

## What it provides

| Component | Purpose |
|---|---|
| `AgentServer` | Composition root — wires executor, store, card provider, responses, streams |
| `ServerConfig` | Server configuration (agent_id, base_url, base_path, discovery_path, timeouts, leases) |
| Protocol handlers | PSR-15 handlers for sendMessage, getTask, cancelTask, message:stream |
| Agent Card handler | Serves the agent card at the discovery endpoint |
| Route registration | `registerRoutes()` for FastRoute router |

## Installation

```bash
composer require a2a-forge/mezzio:^2.0
```

Requires `a2a-forge/core` ^2.0, `mezzio/mezzio` ^3.23,
`laminas/laminas-diactoros` ^3.8, and PSR interfaces.

## Server config

```php
use A2aForge\Mezzio\ServerConfig;

$config = ServerConfig::fromArray([
    'agent_id' => 'my-agent',
    'base_url' => 'https://agent.example.com',
    'base_path' => '/a2a',
    'discovery_path' => '/.well-known/agent-card',
    'execution_timeout_seconds' => 300,
    'lease_seconds' => 300,
    'poll_interval_ms' => 1000,
]);
```

Config keys:

| Key | Type | Default | Description |
|---|---|---|---|
| `agent_id` | string | required | Agent identifier |
| `base_url` | string | required | Agent base URL |
| `base_path` | string | '/a2a' | A2A route base path |
| `discovery_path` | string | '/.well-known/agent-card' | Agent card path |
| `execution_timeout_seconds` | int | 300 | Max execution time |
| `lease_seconds` | int | 300 | Task lease duration |
| `poll_interval_ms` | int | 1000 | Client poll interval |

## Usage example

```php
use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\ServerConfig;

$server = AgentServer::create(
    config: ServerConfig::fromArray($config),
    executor: $myExecutor,
    cardProvider: $myCardProvider,
    tasks: $myStore,
    responses: $responseFactory,
    streams: $streamFactory,
);

$server->registerRoutes($app, 'a2a.');
```

## Routes

| Route | Method | Handler |
|---|---|---|
| `{discoveryPath}` | GET | Agent Card handler |
| `{basePath}` | POST | JSON-RPC handler |
| `{basePath}/message:send` | POST | sendMessage handler |
| `{basePath}/message:stream` | POST | streaming handler |
| `{basePath}/tasks` | GET | task list handler |
| `{basePath}/tasks/{id}:subscribe` | POST | subscribe handler (SSE) |
| `{basePath}/tasks/{id}` | GET | getTask handler |
| `{basePath}/tasks/{id}:cancel` | POST | cancelTask handler |
| `{basePath}/extendedAgentCard` | GET | extended Agent Card handler |

The four `pushNotificationConfigs` routes are registered and rejected with
`PUSH_NOTIFICATION_NOT_SUPPORTED` (-32003 / HTTP 400) because the agent
advertises `pushNotifications: false`.

## Streaming driver

An optional `StreamingTaskDriverInterface` may be passed to
`AgentServer::create()` to start execution in-process for a streaming-submitted
task. By default a task worker owns execution and the streaming handlers only
tail the persisted event history (see
[Streaming](../concepts/streaming.md)).
