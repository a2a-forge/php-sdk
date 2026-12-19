"""Pytest configuration and process management for Part 3 tests.

Starts and stops the A2A Forge PHP server as a subprocess so the Python SDK
client can interoperate with it over real loopback HTTP.
"""

from __future__ import annotations

import os
import signal
import socket
import subprocess
import sys
import time
from typing import Any

import pytest

# The interoperability tests verify protocol behavior, not tracing/telemetry.
# Disable the legacy A2A tracing instrumentation for this test environment.
os.environ.setdefault('OTEL_INSTRUMENTATION_A2A_SDK_ENABLED', 'false')

# Repo root: integration/python-sdk/python/tests/ -> 4 levels up
FORGE_ROOT = os.path.dirname(
    os.path.dirname(
        os.path.dirname(
            os.path.dirname(os.path.abspath(__file__))
        )
    )
)

PHP_BINARY = os.environ.get('PHP_BINARY', 'php')

ROUTER_SCRIPT = os.path.join(
    FORGE_ROOT, 'integration', 'two-agent', 'server', 'router.php'
)

# Use a fixed port from the environment, matching what start-forge-server.sh uses
FORGE_PORT = int(os.environ.get('FORGE_PORT', '8098'))
FORGE_BASE_URL = f'http://127.0.0.1:{FORGE_PORT}'


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(('127.0.0.1', 0))
        s.listen(1)
        port = s.getsockname()[1]
    return port


def wait_for_http(url: str, timeout: float = 15.0) -> None:
    import urllib.request

    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            req = urllib.request.Request(
                url,
                method='GET',
                headers={'A2A-Version': '1.0'},
            )
            with urllib.request.urlopen(req, timeout=1) as resp:
                resp.read()
            return
        except Exception:
            time.sleep(0.1)
    raise RuntimeError(f'Server at {url} did not become ready.')


class ForgeProcess:
    """Owns a PHP built-in server process running the Forge router."""

    def __init__(self, agent: str, port: int, db: str, extra_env: dict[str, str] | None = None):
        self.agent = agent
        self.port = port
        self.db = db
        self.url = f'http://127.0.0.1:{port}'
        self.proc: subprocess.Popen[Any] | None = None
        self.extra_env = extra_env or {}

    def start(self) -> None:
        env = os.environ.copy()
        env.update({
            'A2A_HARNESS_AGENT': self.agent,
            'A2A_HARNESS_DB': self.db,
        })
        env.update(self.extra_env)

        self.proc = subprocess.Popen(
            [PHP_BINARY, '-S', f'127.0.0.1:{self.port}', ROUTER_SCRIPT],
            env=env,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )

        wait_for_http(f'{self.url}/.well-known/agent-card.json')

    def stop(self) -> None:
        if self.proc is None:
            return
        try:
            self.proc.terminate()
            self.proc.wait(timeout=5)
        except subprocess.TimeoutExpired:
            self.proc.kill()
            self.proc.wait(timeout=5)
        except ProcessLookupError:
            pass
        self.proc = None


@pytest.fixture
def forge_researcher():
    """Connect to the already-running Forge researcher on FORGE_PORT."""
    # The server is expected to be started externally via scripts/start-forge-server.sh
    wait_for_http(f'{FORGE_BASE_URL}/.well-known/agent-card.json')

    class _Info:
        url = FORGE_BASE_URL
        port = FORGE_PORT
        db = '/tmp/a2a-forge-researcher.sqlite'

    yield _Info()


@pytest.fixture
def forge_client():
    """Provide a ForgeClient connected to a running Forge researcher."""
    from client.forge_as_server import ForgeClient  # noqa: PLC0415

    async def _factory(base_url: str = FORGE_BASE_URL) -> ForgeClient:
        c = ForgeClient(base_url)
        return c

    return _factory
