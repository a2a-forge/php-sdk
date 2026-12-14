# Two-Agent Interoperability Harness (E6.5)

Live proof that two independently running PHP A2A agents interoperate over
real HTTP using only the extracted A2A Forge packages — no Mona classes,
no in-process delegation, no mocked end-to-end path.

## Topology

```
┌───────────────────────────────┐        loopback HTTP         ┌───────────────────────────────┐
│ coordinator process           │                              │ researcher process            │
│  server/router.php (built-in  │  Agent Card discovery (GET)  │  server/router.php (built-in  │
│  PHP server, mezzio handlers) │ ───────────────────────────▶ │  PHP server, mezzio handlers) │
│  worker.php (CORE TaskWorker) │  SendMessage/GetTask (POST)  │  worker.php (CORE TaskWorker) │
│  own SQLite DB                │ ◀─────────────────────────── │  own SQLite DB                │
└───────────────────────────────┘     JsonRpcA2aClient         └───────────────────────────────┘
        CoordinatorExecutor ── discovers + delegates ──▶ ResearcherExecutor
```

Each agent is a separate OS process with its own HTTP server, its own
worker process, its own SQLite database, and its own port. The
coordinator's executor (`src/CoordinatorExecutor.php`) fetches the
researcher's Agent Card over HTTP and delegates through the native
protocol client (`a2a-forge/client`) with a wait budget. The researcher
(`src/ResearcherExecutor.php`) is deterministic and keyword-scripted
(`delay`, `hold`, `fail`, `crash`) — no LLM involved.

## Running

```bash
composer install
php vendor/bin/phpunit --no-coverage
```

PHPUnit spawns and tears down every process (servers, workers, fake
peers). Ports are allocated from the free-port pool at spawn time; logs
and databases land in a per-run directory under the system temp dir
(`/tmp/a2a-two-agent-*` on macOS/Linux) for post-mortem inspection.
Teardown kills the whole process tree — no orphans.

## Scenarios covered (`tests/TwoAgentInteropTest.php`)

1. Agent Card discovery at a custom discovery path; loud failure at the wrong path.
2. Blocking execution returns the researcher's answer.
3. Async submit + poll to completion; duplicate submit with the same `messageId` returns the same task.
4. A submitted task survives a researcher server restart (same port + DB) and completes.
5. Active task cancellation through the worker (`hold` keyword + cooperative sink).
6. Canceling a completed task returns `TASK_NOT_CANCELABLE` with the remote reason preserved.
7. Short client budget returns still-running with a real handle; the result is then collected.
8. Live coordinator→researcher delegation over HTTP end-to-end.
9. Coordinator propagates peer-unavailable as its own protocol-level task failure.
10. Researcher executor crash is a protocol failure, not a transport failure.
11. Peer unavailable (closed port) is a `connection` transport failure.
12. Unknown remote state (`TASK_STATE_FUTURE`, fake peer) maps lossily to `Failed` with F-A9 metadata.
13. Oversized response (fake peer, 200KB) is rejected by the transport size limit.
14. Invalid Agent Card JSON (fake peer) fails discovery loudly.
15. The HTTP+JSON/REST binding answers on the same server (`POST /a2a/message:send`).

Manual playback uses the same scripts the tests spawn:
`php -S 127.0.0.1:PORT server/router.php` with `A2A_HARNESS_AGENT`,
`A2A_HARNESS_DB` (and for the coordinator,
`A2A_HARNESS_RESEARCHER_ENDPOINT` /
`A2A_HARNESS_RESEARCHER_DISCOVERY`) in the environment, plus
`php worker.php` for async execution.

## Status

Development/test scaffolding for E6.5 acceptance. Not a published
package; path repositories in `composer.json` point at the in-tree
packages (`packages/*` and the repo root).
