# Connecting to a Remote Agent

Using `JsonRpcA2aClient` to communicate with remote A2A agents.

## Step 1: Configure the client

```php
use A2aForge\Client\ClientConfig;
use A2aForge\Client\JsonRpcA2aClient;

$config = ClientConfig::fromArray([
    'endpoint' => 'https://remote-agent.example.com/a2a',
    'protocol_version' => '0.2.0',
    'transport_timeout_seconds' => 30,
    'overall_timeout_seconds' => 60,
    'poll_interval_ms' => 1000,
]);

$client = new JsonRpcA2aClient(
    config: $config,
    http: $psr18Client,
    requests: $psr17RequestFactory,
    streams: $psr17StreamFactory,
);
```

## Step 2: Discover the agent card

```php
$card = $client->discoverAgentCard();
// $card->name, $card->description, $card->skills, $card->authentication
```

## Step 3: Send a message

```php
use A2aForge\Core\A2aMessage;

$response = $client->sendMessage(
    message: A2aMessage::text('Analyze this document', 'ctx-remote-1'),
    taskId: 'task-remote-1',
);
```

## Step 4: Poll for completion

```php
$task = $client->waitForTask('task-remote-1', timeoutMs: 30000);

if ($task->state()->isTerminal()) {
    echo $task->state()->value; // 'completed' | 'failed' | 'canceled'
}
```

## Client methods

| Method | Returns | Description |
|---|---|---|
| `sendMessage()` | `A2aTaskResponse` | Send message, start/receive task |
| `submitTask()` | `A2aTaskResponse` | Submit task with options |
| `getTask()` | `A2aTask` | Get task state |
| `cancelTask()` | `A2aTaskResponse` | Cancel task |
| `waitForTask()` | `A2aTask` | Poll until terminal state |

## Error handling

Transport failures are categorized (see [Errors and Validation](../concepts/errors-and-validation.md)):

```php
use A2aForge\Core\Exception\TimeoutException;
use A2aForge\Core\Exception\TransportException;

try {
    $client->sendMessage($message);
} catch (TimeoutException $e) {
    // Retry with backoff
} catch (TransportException $e) {
    // Surface to user
}
```

## Related documentation

- [a2a-forge/client](../packages/client.md) — JsonRpcA2aClient, ClientConfig, AgentCardDiscovery
- [a2a-forge/client-http](../packages/client-http.md) — bounded HTTP transport
- [Errors and Validation](../concepts/errors-and-validation.md) — error taxonomy and exception hierarchy
- [Building an Agent](building-an-agent.md) — implementing AgentExecutorInterface for remote agents
