"""Python SDK client helper for connecting to A2A Forge servers (Part 3)."""

from __future__ import annotations

import asyncio
import time
from typing import Any

import httpx

from a2a.client import create_client
from a2a.client.client import ClientConfig
from a2a.types import (
    CancelTaskRequest,
    GetTaskRequest,
    Message,
    Part,
    Role,
    SendMessageConfiguration,
    SendMessageRequest,
    TaskState,
)
from a2a.utils.errors import TaskNotFoundError
from google.protobuf.json_format import MessageToDict, ParseDict


class ForgeClient:
    """Thin wrapper around the official A2A Python SDK client for testing
    against an A2A Forge server (JSON-RPC binding).

    Mirrors the concepts of A2aForge\Client\Protocol\JsonRpcA2aClient so that
    the same interoperability scenarios can be exercised from Python.
    """

    def __init__(self, base_url: str, timeout: float = 10.0):
        self.base_url = base_url.rstrip('/')
        self.timeout = timeout
        self.config = ClientConfig(
            streaming=False,
            polling=False,
        )
        self._client = None

    async def _ensure_client(self):
        if self._client is None:
            self._client = await create_client(
                self.base_url,
                client_config=self.config,
            )
        return self._client

    async def send_message(
        self,
        text: str,
        context_id: str,
        message_id: str | None = None,
        task_id: str | None = None,
        return_immediately: bool = False,
        budget_seconds: float | None = None,
    ) -> dict[str, Any]:
        """Send a message and (optionally) wait for a terminal result."""
        client = await self._ensure_client()

        parts = [Part(text=text)]
        message = Message(
            role=Role.ROLE_USER,
            parts=parts,
            message_id=message_id or '',
            context_id=context_id,
        )
        if task_id:
            message.task_id = task_id

        config = SendMessageConfiguration()
        config.return_immediately = return_immediately

        request = SendMessageRequest()
        request.message.CopyFrom(message)
        request.configuration.CopyFrom(config)

        if budget_seconds is None:
            events = []
            async for event in client.send_message(request):
                events.append(event)
            return self._extract_result(events)

        # Blocking with budget: submit with return_immediately, then poll.
        submit_events = []
        async for event in client.send_message(request):
            submit_events.append(event)
            break

        result = self._extract_result(submit_events)
        task_id_result = result.get('task', {}).get('id') or task_id

        # Poll get_task until terminal or budget expires.
        deadline = time.monotonic() + budget_seconds
        last_state_raw = result.get('task', {}).get('status', {}).get('state')
        last_state = (
            TaskState.Name(last_state_raw)
            if isinstance(last_state_raw, int)
            else last_state_raw
        )
        while time.monotonic() < deadline:
            try:
                task = await self._jsonrpc_get_task(task_id_result)
                state = task.status.state
                if state in (
                    TaskState.TASK_STATE_COMPLETED,
                    TaskState.TASK_STATE_FAILED,
                    TaskState.TASK_STATE_CANCELED,
                    TaskState.TASK_STATE_REJECTED,
                ):
                    return {'task': ForgeClient._task_to_dict(task)}
                last_state = TaskState.Name(state)
            except TaskNotFoundError:
                pass
            await asyncio.sleep(0.1)

        return {
            'task': {
                'id': task_id_result,
                'status': {'state': last_state or 'TASK_STATE_SUBMITTED'},
            },
            'still_running': True,
        }

    async def get_task(self, task_id: str, context_id: str) -> dict[str, Any]:
        client = await self._ensure_client()
        try:
            task = await self._jsonrpc_get_task(task_id)
            return {'task': ForgeClient._task_to_dict(task)}
        except TaskNotFoundError:
            return {
                'task': {
                    'id': task_id,
                    'status': {'state': 'TASK_STATE_FAILED'},
                }
            }

    async def _jsonrpc_get_task(self, task_id: str) -> Any:
        """Raw JSON-RPC GetTask via httpx, bypassing the SDK's protobuf parsing.

        The Forge server wraps GetTask results as {"task": {...}} but the SDK's
        Task proto has no "task" field, so parse_lenient silently drops it and
        returns an empty Task. Raw HTTP avoids this mismatch.
        """
        get_req = ParseDict({'id': task_id}, GetTaskRequest())
        envelope = {
            'jsonrpc': '2.0',
            'id': 2,
            'method': 'GetTask',
            'params': MessageToDict(get_req),
        }
        async with httpx.AsyncClient() as http:
            resp = await http.post(
                f'{self.base_url}/a2a',
                json=envelope,
                headers={
                    'A2A-Version': '1.0',
                    'Content-Type': 'application/json',
                },
                timeout=self.timeout,
            )
        body = resp.json()
        if 'error' in body:
            err = body['error']
            code = err.get('code')
            if code == -32602:
                raise TaskNotFoundError(f'Task not found: {task_id}')
            raise TaskNotFoundError(f'GetTask failed: {err.get("message", str(err))}')
        task_dict = body['result']['task']
        from a2a.types import Task
        task = Task()
        from google.protobuf.json_format import ParseDict as _ParseDict
        _ParseDict(task_dict, task, ignore_unknown_fields=True)
        return task

    async def cancel_task(self, task_id: str, context_id: str) -> dict[str, Any]:
        client = await self._ensure_client()
        try:
            task = await self._jsonrpc_cancel_task(task_id)
            return {'task': ForgeClient._task_to_dict(task)}
        except TaskNotFoundError:
            return {
                'task': {
                    'id': task_id,
                    'status': {'state': 'TASK_STATE_FAILED'},
                }
            }

    async def _jsonrpc_cancel_task(self, task_id: str) -> Any:
        """Raw JSON-RPC CancelTask via httpx, bypassing the SDK's protobuf parsing.

        Same wrapping mismatch as GetTask: Forge returns {"task": {...}} but the
        SDK's Task proto has no "task" field.
        """
        cancel_req = ParseDict({'id': task_id}, CancelTaskRequest())
        envelope = {
            'jsonrpc': '2.0',
            'id': 3,
            'method': 'CancelTask',
            'params': MessageToDict(cancel_req),
        }
        async with httpx.AsyncClient() as http:
            resp = await http.post(
                f'{self.base_url}/a2a',
                json=envelope,
                headers={
                    'A2A-Version': '1.0',
                    'Content-Type': 'application/json',
                },
                timeout=self.timeout,
            )
        body = resp.json()
        if 'error' in body:
            err = body['error']
            code = err.get('code')
            if code == -32602:
                raise TaskNotFoundError(f'Task not found: {task_id}')
            raise TaskNotFoundError(f'CancelTask failed: {err.get("message", str(err))}')
        task_dict = body['result']['task']
        from a2a.types import Task
        task = Task()
        from google.protobuf.json_format import ParseDict as _ParseDict
        _ParseDict(task_dict, task, ignore_unknown_fields=True)
        return task

    async def close(self) -> None:
        if self._client is not None:
            await self._client.close()
            self._client = None

    @staticmethod
    def _extract_result(events: list[Any]) -> dict[str, Any]:
        if not events:
            return {'task': None}
        last = events[-1]
        if hasattr(last, 'task') and last.task is not None:
            td = MessageToDict(last.task, preserving_proto_field_name=False)
            if td:
                return {'task': td}
        if hasattr(last, 'message') and last.message is not None:
            return {'message': MessageToDict(last.message, preserving_proto_field_name=False)}
        return {'task': None}

    @staticmethod
    def _task_to_dict(task: Any) -> dict[str, Any]:
        return MessageToDict(task, preserving_proto_field_name=False)
