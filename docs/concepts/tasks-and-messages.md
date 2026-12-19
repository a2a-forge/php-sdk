# Tasks and Messages

The two primary protocol abstractions in A2A Forge: tasks (units of work)
and messages (data exchanged between agents).

## Tasks

A task represents a unit of work delegated from a client agent to a remote
agent. It carries an ID, context ID, state, messages, artifacts, and
metadata.

### Task states

See [A2A Protocol → Task lifecycle states](a2a-protocol.md#task-lifecycle-states)
for the full nine-state matrix and legal transitions.

### Task creation

Tasks are created through `TaskExecutionService::submit()`:

```php
$task = $service->submit(new ExecutionRequest(
    message: A2aMessage::text('Analyze this image', 'ctx-123'),
    taskId: 'task-456',
    acceptedOutputModes: ['text', 'image/png'],
    blocking: true,
    metadata: ['priority' => 'high'],
));
```

### Task retrieval

```php
$task = $store->find('task-456');
```

## Messages

`A2aMessage` is the protocol message type. It supports text content with
optional context ID and message ID.

### Creating messages

```php
// Simple text message
$message = A2aMessage::text('Hello, world', 'ctx-123');

// With explicit message ID
$message = A2aMessage::text('Hello, world', 'ctx-123', 'msg-456');

// Accessors
$message->text();     // 'Hello, world'
$message->contextId(); // 'ctx-123'
$message->messageId(); // 'msg-456'
```

### Message parts

Messages may contain multiple parts (text, file, data). `A2aMessage::text()`
creates a single-text-part message. Multi-part messages are constructed
through the message builder (see API reference).

## Relationship

| Concept | Owns | Belongs to |
|---|---|---|
| Task | Messages | Context |
| Message | Parts | Task |
| Context | Tasks | Conversation |

A context groups related tasks; a task groups related messages; a message
groups parts.

## Related documentation

- [a2a-forge/core](../packages/core.md) — TaskExecutionService, TaskWorker, A2aMessage
- [A2A Protocol](a2a-protocol.md) — task lifecycle states and legal transitions
- [Persistence](persistence.md) — task stores and leasing
- [Streaming](streaming.md) — event delivery for messages
