# Connecting to a Remote Agent

Using `JsonRpcA2aClient` to communicate with remote A2A agents.

## Step 1: Configure the client

```php
use A2aForge\Client\ClientConfig;
use A2aForge\Client\JsonRpcA2aClient;

$config = ClientConfig::fromArray([
    'endpoint' => 'https://remote-agent.example.com/a2a',
    'protocol_version' => '1.0',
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

`ClientConfig::fromArray()` accepts the flat client section or a full
application config nested under `a2a-forge.client`.

## Step 2: Send a message

The client has no agent-card discovery method; the server serves the Agent
Card at its discovery path. Send an `ExecutionRequest` and inspect the
returned `ExecutionResult`:

```php
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\Message;

$result = $client->sendMessage(
    new ExecutionRequest(
        message: Message::text('Analyze this document', 'ctx-remote-1'),
        taskId: 'task-remote-1',
    ),
);
```

Pass a second argument to make `sendMessage()` block until a terminal state
or its wait budget expires:

```php
$result = $client->sendMessage($request, budgetSeconds: 30.0);
```

## Step 3: Poll for completion

`waitForTask()` requires both the task ID and context ID and returns an
`ExecutionResult`; read the `state` property (there is no `state()` accessor):

```php
$task = $client->waitForTask('task-remote-1', 'ctx-remote-1', timeoutSeconds: 30.0);

if ($task->state->isTerminal()) {
    echo $task->state->value; // 'completed' | 'failed' | 'canceled'
}
```

`getTask()` and `cancelTask()` also require the task ID and context ID:

```php
$task = $client->getTask('task-remote-1', 'ctx-remote-1');
$canceled = $client->cancelTask('task-remote-1', 'ctx-remote-1');
```

## Client methods

| Method | Returns | Description |
|---|---|---|
| `sendMessage(ExecutionRequest, ?float $budgetSeconds = null)` | `ExecutionResult` | Send message, start/receive task; optional wait budget |
| `submitTask(ExecutionRequest, ?string $messageId = null)` | `ExecutionResult` | Submit task with options |
| `getTask(string $taskId, string $contextId)` | `ExecutionResult` | Get task state |
| `cancelTask(string $taskId, string $contextId)` | `ExecutionResult` | Cancel task |
| `waitForTask(string $taskId, string $contextId, float $timeoutSeconds = 300.0, int $pollIntervalMs = 500)` | `ExecutionResult` | Poll until terminal state |

## Error handling

Transport and remote errors are returned on the `ExecutionResult` (with an
`A2aError` and metadata such as `a2a.transport_error`); they are not thrown.
Only invalid arguments and invalid configuration throw. Check the result and
its metadata before retrying:

```php
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\Message;

$result = $client->sendMessage(new ExecutionRequest(
    message: Message::text('Analyze this document', 'ctx-remote-1'),
    taskId: 'task-remote-1',
));

if ($result->error !== null) {
    $category = $result->metadata['a2a.transport_error'] ?? null;

    if ($category === 'timeout') {
        // Retry with backoff; the remote task was not cancelled.
    }

    // Surface the failure to the user.
}
```

## Related documentation

- [a2a-forge/client](../packages/client.md) — JsonRpcA2aClient, ClientConfig
- [a2a-forge/client-http](../packages/client-http.md) — bounded HTTP transport
- [Errors and Validation](../concepts/errors-and-validation.md) — error taxonomy and exception hierarchy
- [Building an Agent](building-an-agent.md) — implementing AgentExecutorInterface for remote agents