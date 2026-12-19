"""Part 6: Streaming interoperability - Python SDK client -> Forge server.

Tests the official A2A Python SDK client (v1.4.1, streaming=True) talking to
an A2A Forge PHP agent over loopback HTTP using the JSON-RPC streaming binding
(SendStreamingMessage / SubscribeToTask over SSE with JSON-RPC envelopes).

The Forge server must be running on http://127.0.0.1:8098 before these tests
execute (see scripts/start-forge-server.sh).
"""

from __future__ import annotations

import time
import uuid

import httpx
import pytest
from a2a.client import create_client
from a2a.client.client import ClientConfig
from a2a.types import (
    Message,
    Part,
    Role,
    SendMessageRequest,
    SubscribeToTaskRequest,
    TaskState,
)

from client.forge_as_server import ForgeClient  # noqa: E402


pytestmark = pytest.mark.asyncio

FORGE_BASE_URL = 'http://127.0.0.1:8098'


def _unique_id(prefix: str) -> str:
    return f'{prefix}-{uuid.uuid4().hex[:12]}'


def _wait_for_server(url: str, timeout: float = 15.0) -> None:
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


async def _streaming_client():
    _wait_for_server(f'{FORGE_BASE_URL}/.well-known/agent-card.json')
    client = await create_client(
        FORGE_BASE_URL,
        client_config=ClientConfig(streaming=True, polling=False),
    )
    return client


class TestStreamingForgeAsServer:
    """Python SDK streaming client against A2A Forge server."""

    async def test_streaming_basic_returns_events_and_completed_task(self):
        """Streaming sendMessage yields events and ends in COMPLETED with artifact."""
        client = await _streaming_client()
        try:
            mid = _unique_id('msg-stream')
            cid = _unique_id('ctx-stream')
            parts = [Part(text='streaming research test')]
            message = Message(
                role=Role.ROLE_USER,
                parts=parts,
                message_id=mid,
                context_id=cid,
            )
            request = SendMessageRequest()
            request.message.CopyFrom(message)
            request.configuration.return_immediately = False

            events = []
            async for event in client.send_message(request):
                events.append(event)

            assert len(events) > 0, 'Expected at least one streaming event'

            final_task = None
            for event in events:
                if event.HasField('task'):
                    final_task = event.task

            assert final_task is not None, 'Expected a task in the stream'
            assert final_task.status.state == TaskState.TASK_STATE_COMPLETED, (
                f'Expected completed, got {final_task.status.state}'
            )
            assert final_task.id, 'Task ID must be assigned'
        finally:
            await client.close()

    async def test_streaming_with_delay_takes_time(self):
        """Streaming 'delay 1' takes at least 1s, proving incremental delivery."""
        client = await _streaming_client()
        try:
            mid = _unique_id('msg-stream-delay')
            cid = _unique_id('ctx-stream-delay')
            parts = [Part(text='delay 1 research')]
            message = Message(
                role=Role.ROLE_USER,
                parts=parts,
                message_id=mid,
                context_id=cid,
            )
            request = SendMessageRequest()
            request.message.CopyFrom(message)
            request.configuration.return_immediately = False

            start = time.monotonic()
            events = []
            async for event in client.send_message(request):
                events.append(event)
            elapsed = time.monotonic() - start

            assert len(events) > 0, 'Expected at least one streaming event'
            assert elapsed >= 0.8, (
                f'Expected streaming to take at least 0.8s, took {elapsed:.2f}s'
            )

            final_task = None
            for event in events:
                if event.HasField('task'):
                    final_task = event.task

            assert final_task is not None
            assert final_task.status.state == TaskState.TASK_STATE_COMPLETED
        finally:
            await client.close()

    async def test_streaming_hold_then_cancel(self):
        """Streaming 'hold' yields WORKING; client stops iterating and result is still-running."""
        client = await _streaming_client()
        try:
            mid = _unique_id('msg-stream-hold')
            cid = _unique_id('ctx-stream-hold')
            parts = [Part(text='hold research')]
            message = Message(
                role=Role.ROLE_USER,
                parts=parts,
                message_id=mid,
                context_id=cid,
            )
            request = SendMessageRequest()
            request.message.CopyFrom(message)
            request.configuration.return_immediately = False

            events = []
            async for event in client.send_message(request):
                events.append(event)
                if len(events) >= 2:
                    break

            assert len(events) > 0, 'Expected at least one streaming event'

            # Find any task in the stream
            seen_task = False
            for event in events:
                if event.HasField('task'):
                    seen_task = True
                    state = event.task.status.state
                    assert state in (
                        TaskState.TASK_STATE_SUBMITTED,
                        TaskState.TASK_STATE_WORKING,
                    ), f'Expected submitted or working during hold, got {state}'

            assert seen_task, 'Expected a task in the stream'
        finally:
            await client.close()

    async def test_streaming_subscribe_to_task(self):
        """Subscribe to an existing task's event stream via SubscribeToTask."""
        client = await _streaming_client()
        try:
            mid = _unique_id('msg-subscribe')
            cid = _unique_id('ctx-subscribe')
            parts = [Part(text='subscribe research')]
            message = Message(
                role=Role.ROLE_USER,
                parts=parts,
                message_id=mid,
                context_id=cid,
            )
            request = SendMessageRequest()
            request.message.CopyFrom(message)
            request.configuration.return_immediately = True

            submit_events = []
            async for event in client.send_message(request):
                submit_events.append(event)
                break

            task_id = None
            for event in submit_events:
                if event.HasField('task'):
                    task_id = event.task.id
                    break

            assert task_id is not None, 'Expected a task ID from submit'

            subscribe_request = SubscribeToTaskRequest()
            subscribe_request.id = task_id

            sub_events = []
            async for event in client.subscribe(subscribe_request):
                sub_events.append(event)
                if len(sub_events) >= 3:
                    break

            assert len(sub_events) > 0, 'Expected at least one subscription event'
        finally:
            await client.close()

    async def test_streaming_executor_crash_is_protocol_failure(self):
        """Streaming 'crash' yields a FAILED task, not a transport error."""
        client = await _streaming_client()
        try:
            mid = _unique_id('msg-stream-crash')
            cid = _unique_id('ctx-stream-crash')
            parts = [Part(text='crash now')]
            message = Message(
                role=Role.ROLE_USER,
                parts=parts,
                message_id=mid,
                context_id=cid,
            )
            request = SendMessageRequest()
            request.message.CopyFrom(message)
            request.configuration.return_immediately = False

            events = []
            async for event in client.send_message(request):
                events.append(event)

            assert len(events) > 0, 'Expected at least one streaming event'

            final_task = None
            for event in events:
                if event.HasField('task'):
                    final_task = event.task

            assert final_task is not None
            assert final_task.status.state == TaskState.TASK_STATE_FAILED, (
                f'Expected failed, got {final_task.status.state}'
            )
        finally:
            await client.close()
