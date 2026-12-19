# a2a-forge/client

**Native JSON-RPC protocol client.**

`a2a-forge/client` implements the A2A JSON-RPC client protocol over HTTP.
It depends on `core` and `client-http`.

## What it provides

| Component | Purpose |
|---|---|
| `JsonRpcA2aClient` | Native JSON-RPC client implementing `A2aClientInterface` |
| `ClientConfig` | Client configuration (endpoint, timeouts, discovery path, agent card URL) |
| `AgentCardDiscovery` | Agent card discovery with strict validation |
| Transport errors | Categorized errors (timeout, connection, response_too_large, invalid_response, http_error, sink_failure) |

## Installation

```bash
composer require a2a-forge/client:^1.0
```

Requires `a2a-forge/core` ^1.0 and `a2a-forge/client-http` ^1.0.

## Client config

```php
use A2aForge\Client\ClientConfig;

$config = ClientConfig::fromArray([
    'endpoint' => 'https://agent.example.com/a2a',
    'protocol_version' => '0.2.0',
    'transport_timeout_seconds' => 30,
    'overall_timeout_seconds' => 60,
    'discovery_path' => '/.well-known/agent-card',
    'agent_card_url' => 'https://agent.example.com/.well-known/agent-card',
    'poll_interval_ms' => 1000,
]);
```

Config keys:

| Key | Type | Default | Description |
|---|---|---|---|
| `endpoint` | string | required | Agent A2A endpoint URL |
| `protocol_version` | string | '0.2.0' | A2A protocol version |
| `transport_timeout_seconds` | int | 30 | Per-request transport timeout |
| `overall_timeout_seconds` | int | 60 | Overall operation timeout budget |
| `discovery_path` | string | '/.well-known/agent-card' | Agent card discovery path |
| `agent_card_url` | string | null | Explicit agent card URL |
| `poll_interval_ms` | int | 1000 | Poll interval for waitForTask |

## Usage example

```php
use A2aForge\Client\JsonRpcA2aClient;
use A2aForge\Client\ClientConfig;
use A2aForge\Core\A2aMessage;

$config = ClientConfig::fromArray(['endpoint' => 'https://agent.example.com/a2a']);
$client = new JsonRpcA2aClient($config, $httpClient, $requestFactory, $streamFactory);

$response = $client->sendMessage(
    A2aMessage::text('Hello, remote agent', 'ctx-1'),
    'task-1'
);
```

## Methods

| Method | Description |
|---|---|
| `sendMessage(message, taskId?)` | Send a message and start/receive a task |
| `submitTask(message, taskId?, acceptedOutputModes?, blocking?, metadata?)` | Submit a task |
| `getTask(taskId)` | Retrieve task state |
| `cancelTask(taskId)` | Request task cancellation |
| `waitForTask(taskId, timeoutMs?)` | Poll until terminal state |
