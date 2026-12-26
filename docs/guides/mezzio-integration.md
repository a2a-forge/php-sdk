# Mezzio Integration

Serving A2A agents through Mezzio with PSR-15 handlers.

## Step 1: Install dependencies

```bash
composer require a2a-forge/mezzio:^2.0 mezzio/mezzio laminas/laminas-diactoros
```

## Step 2: Create the server

```php
<?php

declare(strict_types=1);

use A2aForge\Mezzio\AgentServer;
use A2aForge\Mezzio\ServerConfig;

$config = ServerConfig::fromArray([
    'agent_id' => 'my-agent',
    'base_url' => 'https://agent.example.com',
    'base_path' => '/a2a',
    'discovery_path' => '/.well-known/agent-card',
    'execution_timeout_seconds' => 300,
    'lease_seconds' => 300,
]);

$server = AgentServer::create(
    config: $config,
    executor: new MyAgentExecutor(),
    cardProvider: new MyCardProvider(),
    tasks: new SqliteTaskStore(__DIR__ . '/storage/tasks.sqlite'),
    responses: $responseFactory,
    streams: $streamFactory,
);
```

## Step 3: Register routes

```php
$server->registerRoutes($app, 'a2a.');
```

Registers routes:
- `POST /a2a` — JSON-RPC batch of protocol methods
- `POST /a2a/message:send` — sendMessage
- `POST /a2a/message:stream` — streaming (SSE)
- `GET /a2a/tasks` — task list
- `POST /a2a/tasks/{id}:subscribe` — subscribeToTask (SSE)
- `GET /a2a/tasks/{id}` — getTask
- `POST /a2a/tasks/{id}:cancel` — cancelTask
- `GET /a2a/extendedAgentCard` — extended Agent Card
- `GET /.well-known/agent-card` — Agent Card

## Step 4: Wire into Mezzio application

```php
$app = \Mezzio\Application::create($container);
$server->registerRoutes($app, 'a2a.');
```

Run with PHP's built-in server or a production SAPI:

```bash
php -S 0.0.0.0:8080 -t public public/index.php
```

## Route prefix

The `namePrefix` argument to `registerRoutes()` (default `'a2a.'`) is
prefixed to route names for Mezzio URL generation.

## Related documentation

- [a2a-forge/mezzio](../packages/mezzio.md) — AgentServer, ServerConfig, route definitions
- [Architecture](../concepts/architecture.md) — five-package design and composition root
- [Streaming](../concepts/streaming.md) — optional StreamingTaskDriverInterface for in-process execution
- [First Agent](../getting-started/first-agent.md) — minimal agent example
