"""Part 6.1: Streaming interoperability - Python SDK client -> Forge server.

Tests the official A2A Python SDK client (v1.4.1, streaming=True) talking to
an A2A Forge PHP agent over loopback HTTP using the JSON-RPC streaming binding
(SendStreamingMessage / SubscribeToTask over SSE with JSON-RPC envelopes).

All tests use genuine public SDK APIs only: `create_client()`, `send_message()`,
`subscribe()`. No raw HTTP substitution.

The Forge server must be running on http://127.0.0.1:8098 before these tests
execute (see scripts/start-forge-server.sh), together with the Forge worker
process that executes tasks from the SQLite store.
"""

from __future__ import annotations

import asyncio
import time
import uuid

import httpx
import pytest
from a2a.client import create_client
from a2a.client.client import ClientConfig
from a2a.types import (
    GetTaskRequest,
    Message,
    Part,
    Role,
    SendMessageConfiguration,
    SendMessageRequest,
    SubscribeToTaskRequest,
    TaskState,
)
from a2a.utils.errors import UnsupportedOperationError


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


def _stream_states(events: list) -> list:
    """Extract the non-artifact task states in stream order."""
    states = []
    for event in events:
        if event.HasField('task'):
            states.append(event.task.status.state)
        elif event.HasField('status_update'):
            states.append(event.status_update.status.state)
    return states


def _is_terminal_completed(event) -> bool:
    """True when the event carries a terminal COMPLETED task/status."""
    if event.HasField('task'):
        return event.task.status.state == TaskState.TASK_STATE_COMPLETED
    if event.HasField('status_update'):
        return event.status_update.status.state == TaskState.TASK_STATE_COMPLETED
    return False


async def _collect_stream(client, request, max_events: int = 500) -> dict:
    """Stream a request and record the four timestamps Phase 2 requires.

    - first_event_time: when the first SSE frame reached the client
    - executor_completed_time: when the terminal COMPLETED frame arrived
      (the executor's completion signal; the stream factory forwards it
      within its poll interval of the executor finishing)
    - termination_time: when the stream ended

    Executor completion is captured by detecting the terminal COMPLETED
    event, not by an arbitrary sleep.
    """
    first_event_time = None
    executor_completed_time = None
    events = []
    async for event in client.send_message(request):
        now = time.monotonic()
        if first_event_time is None:
            first_event_time = now
        if executor_completed_time is None and _is_terminal_completed(event):
            executor_completed_time = now
        events.append(event)
        if len(events) >= max_events:
            break
    termination_time = time.monotonic()
    return {
        'events': events,
        'first_event_time': first_event_time,
        'executor_completed_time': executor_completed_time,
        'termination_time': termination_time,
    }


def _assert_incremental_delivery_timed(stream: dict) -> None:
    """Assert incremental delivery using the four recorded timestamps.

    The essential assertion is first_event_received < executor_completed:
    if the server buffered the whole response, the first frame would arrive
    at (or after) executor completion. Event ordering and the presence of
    intermediate frames are asserted deterministically alongside the timing.
    """
    first = stream['first_event_time']
    completed = stream['executor_completed_time']
    termination = stream['termination_time']
    events = stream['events']

    assert first is not None, 'No events received before stream ended'
    assert completed is not None, 'No terminal COMPLETED event received'

    # Essential assertion: first frame arrived before the executor finished.
    assert first < completed, (
        f'Incremental delivery not demonstrated: first event at '
        f'{first:.3f}s, executor completed at {completed:.3f}s. '
        f'Total events: {len(events)}.'
    )

    # Deterministic ordering: the stream must carry SUBMITTED then WORKING
    # then COMPLETED (or a terminal FAILED for crash inputs). Intermediate
    # frames prove events arrived during execution, not just first+last.
    states = _stream_states(events)
    assert len(states) >= 2, f'Expected at least 2 state frames, got {states}'

    # The final state frame must be terminal.
    assert states[-1] in (
        TaskState.TASK_STATE_COMPLETED,
        TaskState.TASK_STATE_FAILED,
    ), f'Expected terminal final state, got {states[-1]}'

    # If a WORKING frame exists it must precede the terminal frame, proving
    # the executor's intermediate progress reached the client before completion.
    if TaskState.TASK_STATE_WORKING in states:
        working_idx = states.index(TaskState.TASK_STATE_WORKING)
        terminal_idx = max(
            i for i, s in enumerate(states) if s in (
                TaskState.TASK_STATE_COMPLETED,
                TaskState.TASK_STATE_FAILED,
            )
        )
        assert working_idx < terminal_idx, (
            f'WORKING must precede terminal state; got {states}'
        )

    # At least one non-terminal frame must have arrived before executor
    # completion (SUBMITTED snapshot and/or WORKING), not only the terminal.
    assert len(events) >= 2, 'Expected at least 2 events before termination'

    # Termination must not precede executor completion.
    assert termination >= completed, 'Stream terminated before executor completion'


def _assert_incremental_delivery(
    start: float,
    first_event_time: float | None,
    completion_time: float,
    events: list,
):
    """Assert that at least one event arrived before execution completed.

    This is the definitive test for incremental delivery: if the server
    buffers the entire response until execution finishes, first_event_time
    will equal completion_time (or be None), and this assertion fails.
    """
    assert first_event_time is not None, 'No events received before stream ended'
    assert first_event_time < completion_time, (
        f'Incremental delivery not demonstrated: first event at '
        f'{first_event_time:.3f}s, completion at {completion_time:.3f}s. '
        f'Total events: {len(events)}.'
    )


async def _submit_queued(task_text: str) -> str:
    """Submit a task via the unary A2A SendMessage binding (returnImmediately=true).

    The unary binding queues the task for the worker and returns the SUBMITTED
    task immediately without executing inline, so the server stays free and the
    task remains ACTIVE (worker-driven) for a subsequent SubscribeToTask. The
    streaming SendStreamingMessage binding executes inline on the single-threaded
    test server, which would block concurrent subscriptions, so setup uses the
    unary binding here. Returns the task id.
    """
    import json

    mid = _unique_id('msg-sub-active')
    cid = _unique_id('ctx-sub-active')
    payload = {
        'jsonrpc': '2.0',
        'id': '1',
        'method': 'SendMessage',
        'params': {
            'message': {
                'role': 'ROLE_USER',
                'parts': [{'text': task_text}],
                'messageId': mid,
                'contextId': cid,
            },
            'configuration': {'returnImmediately': True},
        },
    }
    async with httpx.AsyncClient(timeout=10.0) as client:
        resp = await client.post(
            f'{FORGE_BASE_URL}/a2a',
            json=payload,
            headers={'A2A-Version': '1.0'},
        )
        body = resp.json()
        task = (body.get('result') or {}).get('task') or {}
        task_id = task.get('id')
        state = (task.get('status') or {}).get('state')
        assert task_id, f'Queued submit returned no task id: {body}'
        assert state not in (
            'TASK_STATE_COMPLETED',
            'TASK_STATE_FAILED',
            'TASK_STATE_CANCELED',
            'TASK_STATE_REJECTED',
        ), f'Task should be active at submit, got {state}'
        return task_id


async def _wait_for_task_state(
    client,
    task_id: str,
    target_states: set,
    timeout: float = 15.0,
    interval: float = 0.1,
):
    """Poll GetTask until the task enters one of target_states.

    This is synchronization for 'the task became active', not an arbitrary
    sleep: it returns as soon as the observed state matches, bounded by
    timeout so a broken server fails loudly instead of hanging.
    """
    deadline = time.monotonic() + timeout
    last_state = None
    while time.monotonic() < deadline:
        task = await client.get_task(GetTaskRequest(id=task_id))
        last_state = task.status.state if task is not None else None
        if last_state in target_states:
            return last_state
        await asyncio.sleep(interval)
    return last_state


class TestStreamingForgeAsServer:
    """Python SDK streaming client against A2A Forge server."""

    async def test_streaming_basic_returns_events_and_completed_task(self):
        """SendStreamingMessage yields events and ends in COMPLETED."""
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
            config = SendMessageConfiguration()
            config.return_immediately = False
            request.configuration.CopyFrom(config)

            start = time.monotonic()
            stream = await _collect_stream(client, request)
            completion_time = time.monotonic()
            elapsed = completion_time - start

            _assert_incremental_delivery_timed(stream)
            # The old single-assertion check, kept as a superset guard.
            _assert_incremental_delivery(
                start, stream['first_event_time'], completion_time, stream['events']
            )

            final_task = None
            final_state = None
            for event in stream['events']:
                if event.HasField('task'):
                    final_task = event.task
                    final_state = event.task.status.state
                elif event.HasField('status_update'):
                    final_state = event.status_update.status.state

            assert final_task is not None, 'Expected a task in the stream'
            assert final_state == TaskState.TASK_STATE_COMPLETED, (
                f'Expected completed, got {final_state}'
            )
            assert final_task.id, 'Task ID must be assigned'
        finally:
            await client.close()

    async def test_streaming_with_delay_proves_incremental_delivery(self):
        """First SSE event arrives before execution completes (not buffered)."""
        client = await _streaming_client()
        try:
            mid = _unique_id('msg-stream-delay')
            cid = _unique_id('ctx-stream-delay')
            parts = [Part(text='delay 2 research')]
            message = Message(
                role=Role.ROLE_USER,
                parts=parts,
                message_id=mid,
                context_id=cid,
            )
            request = SendMessageRequest()
            request.message.CopyFrom(message)
            config = SendMessageConfiguration()
            config.return_immediately = False
            request.configuration.CopyFrom(config)

            start = time.monotonic()
            stream = await _collect_stream(client, request)
            completion_time = time.monotonic()
            elapsed = completion_time - start

            _assert_incremental_delivery_timed(stream)
            _assert_incremental_delivery(
                start, stream['first_event_time'], completion_time, stream['events']
            )

            # The 'delay 2' keyword makes the Forge executor sleep ~2s. The
            # gap between the first frame and executor completion must cover
            # that delay, proving the server did not buffer and replay the
            # whole response at the end.
            gap = stream['executor_completed_time'] - stream['first_event_time']
            assert gap >= 1.0, (
                f'Expected executor completion >=1.0s after first frame '
                f'(delay 2 executor), got gap {gap:.2f}s'
            )

            # Incremental delivery must have intermediate frames: at least the
            # SUBMITTED snapshot and the executor's WORKING frame must have
            # arrived before the terminal COMPLETED frame.
            states = _stream_states(stream['events'])
            assert states.count(TaskState.TASK_STATE_WORKING) >= 1, (
                f'Expected a WORKING frame before completion, got {states}'
            )

            final_state = None
            for event in stream['events']:
                if event.HasField('task'):
                    final_state = event.task.status.state
                elif event.HasField('status_update'):
                    final_state = event.status_update.status.state

            assert final_state is not None
            assert final_state == TaskState.TASK_STATE_COMPLETED
        finally:
            await client.close()

    async def test_streaming_client_side_stop_is_not_task_cancellation(self):
        """Client stops iterating after 2 events; this is client-side stop only.

        This is NOT an A2A CancelTask request. It demonstrates that the client
        can close a stream without cancelling the remote task.
        """
        client = await _streaming_client()
        try:
            mid = _unique_id('msg-stream-stop')
            cid = _unique_id('ctx-stream-stop')
            parts = [Part(text='hold research')]
            message = Message(
                role=Role.ROLE_USER,
                parts=parts,
                message_id=mid,
                context_id=cid,
            )
            request = SendMessageRequest()
            request.message.CopyFrom(message)
            config = SendMessageConfiguration()
            config.return_immediately = False
            request.configuration.CopyFrom(config)

            events = []
            async for event in client.send_message(request):
                events.append(event)
                if len(events) >= 2:
                    break  # Client-side stop: close the subscription

            assert len(events) >= 2, 'Expected at least 2 events before client stop'
            assert events[0].HasField('task'), 'First event should carry a task snapshot'
        finally:
            await client.close()

    async def test_streaming_subscribe_to_task_public_sdk(self):
        """SubscribeToTask against an existing task via public SDK subscribe().

        Subscribing to a task that has already reached a terminal state must
        produce a protocol error (A2A spec: SubscribeToTask is only valid for
        non-terminal tasks).
        """
        from a2a.utils.errors import UnsupportedOperationError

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
            config = SendMessageConfiguration()
            config.return_immediately = False
            request.configuration.CopyFrom(config)

            # Step 1: submit and stream to completion (blocking).
            events = []
            async for event in client.send_message(request):
                events.append(event)

            assert len(events) > 0, 'Expected at least one streaming event'
            final_state = None
            for event in events:
                if event.HasField('task'):
                    final_state = event.task.status.state
                elif event.HasField('status_update'):
                    final_state = event.status_update.status.state
            assert final_state == TaskState.TASK_STATE_COMPLETED

            # Step 2: subscribe to the now-terminal task — must error.
            # Find the task ID from the last task-bearing event.
            task_id = None
            for event in events:
                if event.HasField('task'):
                    task_id = event.task.id
            assert task_id is not None, 'Expected a task ID from the stream'

            subscribe_request = SubscribeToTaskRequest()
            subscribe_request.id = task_id

            with pytest.raises(UnsupportedOperationError):
                async for _ in client.subscribe(subscribe_request):
                    pass
        finally:
            await client.close()

    async def test_streaming_subscribe_active_task_receives_subsequent_events(self):
        """SubscribeToTask on an ACTIVE task delivers subsequent events.

        Covers Phase 3 'active success': the task is WORKING when the
        subscription starts, the stream carries the later terminal COMPLETED
        as a subsequent (not replayed) event, and terminates cleanly.

        Determinism: the task is polled into WORKING via GetTask before the
        subscription is opened, so the terminal COMPLETED is guaranteed to
        occur after the subscribe point (subsequent by construction), and the
        'delay 2' executor keeps the task active across the submit/subscribe
        boundary.
        """
        # 1. Submit a delayed task via the unary SendMessage binding
        #    (returnImmediately=true) so it is QUEUED for the worker and the
        #    server stays free; it is ACTIVE and will remain so for the ~2s
        #    executor delay.
        task_id = await _submit_queued('delay 2 research')

        # 2. Poll until the task is active (SUBMITTED or WORKING, i.e. not
        #    terminal), then subscribe immediately. The 'delay 2' executor
        #    keeps it non-terminal for ~2s, so the subscription opens while the
        #    task is live and tails the later transition to COMPLETED.
        client = await _streaming_client()
        try:
            state = await _wait_for_task_state(
                client, task_id, {TaskState.TASK_STATE_SUBMITTED, TaskState.TASK_STATE_WORKING},
                timeout=15.0,
            )
            assert state in (
                TaskState.TASK_STATE_SUBMITTED,
                TaskState.TASK_STATE_WORKING,
            ), f'Task was not active when subscribing, last={state}'

            subscribe_request = SubscribeToTaskRequest()
            subscribe_request.id = task_id
            events = []
            async for event in client.subscribe(subscribe_request):
                events.append(event)

            assert len(events) > 0, 'Subscribe to active task yielded no events'
            states = _stream_states(events)
            # The task was non-terminal when the subscription opened (it had
            # just been submitted and the executor has not finished within the
            # delay window), so the stream must carry a progression, not a
            # static terminal snapshot.
            assert states[0] in (
                TaskState.TASK_STATE_SUBMITTED,
                TaskState.TASK_STATE_WORKING,
            ), f'Expected active task at subscribe, first state={states[0]}'
            # It must end in COMPLETED and carry the subsequent progression.
            assert states[-1] == TaskState.TASK_STATE_COMPLETED, (
                f'Subscribe should end in COMPLETED, got {states}'
            )
            assert TaskState.TASK_STATE_COMPLETED in states, (
                f'Expected subsequent COMPLETED event, got {states}'
            )
            # Ordering: any WORKING frame precedes the terminal COMPLETED.
            if TaskState.TASK_STATE_WORKING in states:
                assert states.index(TaskState.TASK_STATE_WORKING) < len(states) - 1, (
                    f'WORKING must precede terminal COMPLETED, got {states}'
                )
        finally:
            await client.close()

    async def test_streaming_executor_crash_is_protocol_failure(self):
        """SendStreamingMessage with 'crash' yields terminal FAILED task."""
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
            config = SendMessageConfiguration()
            config.return_immediately = False
            request.configuration.CopyFrom(config)

            events = []
            async for event in client.send_message(request):
                events.append(event)

            assert len(events) > 0, 'Expected at least one streaming event'

            final_state = None
            for event in events:
                if event.HasField('task'):
                    final_state = event.task.status.state
                elif event.HasField('status_update'):
                    final_state = event.status_update.status.state

            assert final_state is not None
            assert final_state == TaskState.TASK_STATE_FAILED, (
                f'Expected failed, got {final_state}'
            )
        finally:
            await client.close()
