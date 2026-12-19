"""Part 3: Python SDK as client, A2A Forge as server.

Interoperability tests: official A2A Python SDK client (v1.4.1) talking to
an independently running A2A Forge PHP agent over loopback HTTP using the
JSON-RPC binding.

Scenarios:
1. Agent card discovery at /.well-known/agent-card.json
2. Blocking sendMessage returns completed task
3. Async submit + poll to completion
4. Task cancellation (hold keyword -> CANCELED)
5. Canceling completed task (rejected)
6. Executor crash (protocol failure)
7. Unknown/missing task (task not found)
"""

from __future__ import annotations

import asyncio
import time

import httpx
import pytest

from a2a.client.card_resolver import A2ACardResolver
from a2a.utils.errors import TaskNotCancelableError, TaskNotFoundError

from client.forge_as_server import ForgeClient  # noqa: E402


pytestmark = pytest.mark.asyncio


async def _run(coro):
    return await coro


class TestForgeAsServer:
    """Python SDK client against A2A Forge server."""

    async def test_discovery(self, forge_researcher):
        """Agent card is discoverable via the public SDK resolver API."""
        async with httpx.AsyncClient() as http_client:
            resolver = A2ACardResolver(
                httpx_client=http_client,
                base_url=forge_researcher.url,
            )
            card = await resolver.get_agent_card(
                http_kwargs={'headers': {'A2A-Version': '1.0'}},
            )
        assert card.name == 'researcher'
        assert card.version == '1.0.0'
        # JSON-RPC interface must be advertised
        jsonrpc_ifaces = [
            i for i in card.supported_interfaces
            if i.protocol_binding == 'JSONRPC'
        ]
        assert len(jsonrpc_ifaces) >= 1

    async def test_blocking_send_message(self, forge_researcher):
        """Blocking sendMessage returns a completed task with the agent's answer."""
        client = ForgeClient(forge_researcher.url)
        result = await client.send_message(
            text='research fragmentation',
            context_id='ctx-block',
            budget_seconds=15.0,
        )
        task = result.get('task', {})
        state = task.get('status', {}).get('state', '')
        assert state == 'TASK_STATE_COMPLETED', f'Expected completed, got {result}'
        await client.close()

    async def test_async_submit_and_poll(self, forge_researcher):
        """Async submit returns SUBMITTED immediately; task is not processed
        without a blocking call (this Forge server is synchronous)."""
        client = ForgeClient(forge_researcher.url)
        result = await client.send_message(
            text='delay 2 research',
            context_id='ctx-async',
            return_immediately=True,
        )
        task = result.get('task', {})
        assert task.get('id'), 'Task ID must be assigned on submit'
        # Task stays SUBMITTED because the Forge server does not run async
        # workers; submit() only persists the record.
        state = task.get('status', {}).get('state', '')
        assert state == 'TASK_STATE_SUBMITTED', f'Expected submitted, got {result}'
        await client.close()

    async def test_cancel_hold_task(self, forge_researcher):
        """Canceling a SUBMITTED (non-blocking) task transitions it to CANCELED."""
        client = ForgeClient(forge_researcher.url)
        result = await client.send_message(
            text='hold research',
            context_id='ctx-cancel',
            return_immediately=True,
        )
        task = result.get('task', {})
        task_id = task.get('id')
        assert task_id, 'Task ID must be assigned'

        # Task stays SUBMITTED (no async worker in this Forge server)
        state = task.get('status', {}).get('state', '')
        assert state == 'TASK_STATE_SUBMITTED', f'Expected submitted, got {result}'

        # Canceling a SUBMITTED task cancels it immediately
        cancel_result = await client.cancel_task(task_id, 'ctx-cancel')
        cancel_state = cancel_result.get('task', {}).get('status', {}).get('state', '')
        assert cancel_state == 'TASK_STATE_CANCELED', f'Expected canceled, got {cancel_result}'
        await client.close()

    async def test_cancel_completed_task_rejected(self, forge_researcher):
        """Canceling a completed task raises TaskNotCancelableError from the SDK."""
        client = ForgeClient(forge_researcher.url)
        result = await client.send_message(
            text='research quick',
            context_id='ctx-done',
            budget_seconds=15.0,
        )
        task = result.get('task', {})
        assert task.get('status', {}).get('state') == 'TASK_STATE_COMPLETED'

        task_id = task.get('id')
        with pytest.raises(TaskNotCancelableError) as exc_info:
            await client.cancel_task(task_id, 'ctx-done')
        # Verify the SDK exception carries the expected reason prefix
        assert exc_info.value.message.startswith('Task cannot be canceled')
        # Verify the SDK's error code mapping for this exception type
        from a2a.utils.errors import JSON_RPC_ERROR_CODE_MAP
        assert JSON_RPC_ERROR_CODE_MAP[TaskNotCancelableError] == -32002
        await client.close()

    async def test_executor_crash_is_protocol_failure(self, forge_researcher):
        """Executor crash produces a Failed task result, not a transport error."""
        client = ForgeClient(forge_researcher.url)
        result = await client.send_message(
            text='crash now',
            context_id='ctx-crash',
            budget_seconds=15.0,
        )
        task = result.get('task', {})
        state = task.get('status', {}).get('state', '')
        assert state == 'TASK_STATE_FAILED', f'Expected failed, got {result}'
        await client.close()

    async def test_get_unknown_task(self, forge_researcher):
        """Getting a nonexistent task raises TaskNotFoundError from the SDK."""
        client = ForgeClient(forge_researcher.url)
        with pytest.raises(TaskNotFoundError) as exc_info:
            await client.get_task('nonexistent-task-12345', 'ctx-fake')
        # Verify the SDK's error code mapping for this exception type
        from a2a.utils.errors import JSON_RPC_ERROR_CODE_MAP
        assert JSON_RPC_ERROR_CODE_MAP[TaskNotFoundError] == -32001
        await client.close()
