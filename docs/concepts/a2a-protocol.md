# A2A Protocol

A2A Forge implements the [Agent2Agent (A2A)](https://a2a-protocol.org)
protocol for PHP agents. A2A defines how AI agents discover, delegate to,
and communicate with each other through a standardized HTTP-based interface.

## Core protocol concepts

| Concept | Description |
|---|---|
| **Agent Card** | Machine-readable description of an agent's capabilities, skills, and authentication requirements |
| **Task** | A unit of work delegated from a client agent to a remote agent |
| **Message** | Protocol data exchanged between agents (text, parts, attachments) |
| **Skill** | A named capability an agent exposes, with input/output modes |
| **Artifact** | Output produced by a task (file, text, structured data) |

## Task lifecycle states

Nine states are defined (`TaskState`):

| State | Meaning |
|---|---|
| `submitted` | Task accepted, not yet started |
| `working` | Task in progress |
| `completed` | Task finished successfully |
| `failed` | Task failed |
| `canceled` | Task canceled by client |
| `input-required` | Agent needs more input from client |
| `rejected` | Task rejected by agent |
| `auth-required` | Authentication needed to proceed |
| `unspecified` | Unknown/uncategorized state |

## Legal transitions

A state machine enforces legal transitions. `TaskExecutionService` rejects
any attempt to transition outside the matrix:

- `submitted` → `working`, `completed`, `failed`, `canceled`, `input-required`, `rejected`, `auth-required`
- `working` → `completed`, `failed`, `canceled`, `input-required`, `auth-required`
- `input-required` → `working`, `completed`, `failed`, `canceled`
- `auth-required` → `working`, `completed`, `failed`, `canceled`

Terminal states: `completed`, `failed`, `canceled`, `rejected`.

## A2A RPC methods

A2A Forge implements these JSON-RPC 2.0 methods:

| Method | Direction | Description |
|---|---|---|
| `SendMessage` | Client → Agent | Send a message and start/receive a task |
| `GetTask` | Client → Agent | Retrieve task state by ID |
| `CancelTask` | Client → Agent | Request task cancellation |
| `SendStreamingMessage` | Client → Agent | Streaming message delivery (SSE) |
| `CreateTaskPushNotificationConfig`, `GetTaskPushNotificationConfig`, `ListTaskPushNotificationConfigs`, `DeleteTaskPushNotificationConfig` | Client → Agent | Configure push notifications *(not implemented; rejected with -32003 PUSH_NOTIFICATION_NOT_SUPPORTED)* |

Protocol handshake uses an `AgentCard` endpoint (`/.well-known/agent-card`
by default).

## F-A9 lossless mapping

Remote A2A servers may return states not in the nine-state matrix. A2A Forge
maps any unknown remote state to `failed` while preserving the raw remote
state in metadata, so no information is lost (F-A9 lossless mapping).

## Protocol boundary

`a2a-forge/core` owns protocol semantics with **zero dependencies**. No
PSR interfaces, no HTTP client, no persistence. Transport bindings are
deliberately separate packages.

## Related documentation

- [Package Overview](../packages/index.md) — all five packages and their responsibilities
- [a2a-forge/core](../packages/core.md) — protocol types, task lifecycle, execution contracts
- [Tasks and Messages](tasks-and-messages.md) — task lifecycle and message types
- [Streaming](streaming.md) — event delivery and cursor-tail semantics
