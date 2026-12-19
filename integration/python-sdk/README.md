# Python SDK Interoperability (Phase 18 Part 4)

Independent interoperability between **A2A Forge** (PHP) and the **official
A2A Python SDK** (v1.4.1, `a2aproject/a2a-python`), in both directions:

| Part | Direction | Server | Client | Tests |
|------|-----------|--------|--------|-------|
| Part 3 | Forge → SDK | A2A Forge (PHP) | Python SDK | `python/tests/test_forge_as_server.py` |
| Part 4 | SDK → Forge | Python SDK | A2A Forge (PHP) | `php/tests/PythonSdkAsServerTest.php` |

## Topology

```
Part 3:                              Part 4:
┌─────────────┐ HTTP/JSON-RPC        ┌─────────────┐
│ Python SDK  │ ◄─────────────────── │ A2A Forge   │
│   client    │     (client→server)  │   client    │
└─────────────┘                      └─────────────┘
       ▲                                   ▲
       │                                   │
┌─────────────┐                     ┌─────────────┐
│ A2A Forge   │                     │ Python SDK  │
│   server    │                     │   server    │
└─────────────┘                     └─────────────┘
```

Both agents run as independent OS processes on loopback HTTP. No shared
memory, no in-process delegation, no mocks — every scenario crosses a real
socket.

## Directory layout

```
integration/python-sdk/
├── README.md                      (this file)
├── composer.json                  PHP: Forge client deps (Part 4)
├── phpunit.xml.dist               PHPUnit config (Part 4)
├── php/
│   └── tests/
│       └── PythonSdkAsServerTest.php   Part 4 tests
├── python/
│   ├── requirements.txt           Python: a2a-sdk==1.4.1, uvicorn
│   ├── server/
│   │   └── app.py                 Python SDK A2A server (Part 4)
│   ├── client/
│   │   └── forge_as_server.py     Python SDK client wrapper (Part 3)
│   └── tests/
│       ├── conftest.py            Process management (Part 3)
│       └── test_forge_as_server.py Part 3 tests
└── scripts/
    ├── start-forge-server.sh      Start PHP Forge server (Part 3)
    ├── start-python-server.sh     Start Python SDK server (Part 4)
    └── stop-all.sh                Stop all test servers
```

## Test scenarios (both directions)

1. **Agent Card discovery** at `/.well-known/agent-card.json` — card name,
   version, and JSON-RPC interface advertisement.
2. **Blocking sendMessage** — returns a completed task with the agent's echo.
3. **Async submit + poll** — `submitTask` returns `Submitted`; `waitForTask`
   polls until `Completed`.
4. **Task cancellation** — `hold` keyword keeps task in `WORKING`; cancel
   yields `CANCELED`.
5. **Cancel completed task** — rejected with `TASK_NOT_CANCELABLE`.
6. **Executor crash** — `crash` keyword raises; result is `Failed` with no
   transport error metadata (protocol failure, not transport failure).
7. **Unknown task** — `getTask` on a nonexistent ID returns `Failed`.
8. **Short budget** — `sendMessage` with a budget returns `still_running`;
   `waitForTask` collects the result later.

## Running

### Prerequisites

- PHP 8.3+ with the A2A Forge packages (core, client, client-http)
- Python 3.10+ with `a2a-sdk==1.4.1` and `uvicorn`

### Part 3: Python SDK client → A2A Forge server

```bash
# Terminal 1: start the Forge server
./scripts/start-forge-server.sh 8098

# Terminal 2: install Python deps and run tests
cd python
pip install -r requirements.txt
python -m pytest tests/test_forge_as_server.py -v
```

### Part 4: A2A Forge client → Python SDK server

```bash
# Terminal 1: start the Python SDK server
./scripts/start-python-server.sh 8099

# Terminal 2: install PHP deps and run tests
cd php
composer install
php vendor/bin/phpunit --no-coverage
```

### Cleanup

```bash
./scripts/stop-all.sh
```

## Deterministic executor keywords (Python SDK server)

| Keyword | Behavior |
|---------|----------|
| `delay <n>` | Sleeps n seconds (default 2s) before completing |
| `hold` | Stays in WORKING until cancelled |
| `fail` | Fails immediately |
| `crash` | Raises an exception (protocol failure) |
| (none) | Completes immediately with echo response |
