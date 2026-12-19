import argparse
import asyncio
import contextlib
import logging

import uvicorn
from fastapi import FastAPI

from a2a.server.agent_execution.agent_executor import AgentExecutor
from a2a.server.agent_execution.context import RequestContext
from a2a.server.events.event_queue import EventQueue
from a2a.server.request_handlers import DefaultRequestHandler
from a2a.server.routes import (
    add_a2a_routes_to_fastapi,
    create_agent_card_routes,
    create_jsonrpc_routes,
)
from a2a.server.tasks.inmemory_task_store import InMemoryTaskStore
from a2a.server.tasks.task_updater import TaskUpdater
from a2a.types import (
    AgentCapabilities,
    AgentCard,
    AgentInterface,
    AgentProvider,
    AgentSkill,
    Message,
    Part,
    Role,
    Task,
    TaskState,
    TaskStatus,
)
from a2a.helpers.proto_helpers import get_message_text

logger = logging.getLogger(__name__)


class TestExecutor(AgentExecutor):
    """Deterministic test executor for Python SDK interoperability.

    Keywords in the user message control behavior:
    - 'delay <n>'   : sleeps n seconds before completing (default 2s)
    - 'hold'        : stays in WORKING until cancelled (cancel testing)
    - 'fail'        : transitions to FAILED immediately
    - 'crash'       : raises an exception (protocol failure testing)
    - default       : completes immediately with echo response
    """

    async def cancel(
        self, context: RequestContext, event_queue: EventQueue
    ) -> None:
        task_id = context.task_id or ''
        updater = TaskUpdater(
            event_queue=event_queue,
            task_id=task_id,
            context_id=context.context_id or '',
        )
        await updater.cancel()

    async def execute(
        self, context: RequestContext, event_queue: EventQueue
    ) -> None:
        user_message = context.message
        task_id = context.task_id
        context_id = context.context_id

        if not user_message or not task_id or not context_id:
            return

        query = get_message_text(user_message)

        await event_queue.enqueue_event(
            Task(
                id=task_id,
                context_id=context_id,
                status=TaskStatus(state=TaskState.TASK_STATE_SUBMITTED),
                history=[user_message],
            )
        )

        updater = TaskUpdater(
            event_queue=event_queue,
            task_id=task_id,
            context_id=context_id,
        )

        working_message = updater.new_agent_message(
            parts=[Part(text='Processing...')]
        )
        await updater.start_work(message=working_message)

        if 'crash' in query:
            raise RuntimeError('simulated executor crash for keyword: crash')

        if 'fail' in query:
            await updater.failed(
                message=updater.new_agent_message(
                    parts=[Part(text='Task failed as requested by keyword: fail')]
                )
            )
            return

        if 'hold' in query:
            # Stay in WORKING until the framework cancels this task and
            # calls cancel(), which publishes CANCELED to the queue.
            try:
                await asyncio.sleep(300)
            except asyncio.CancelledError:
                return
            return

        delay = self._parse_delay(query)
        if delay > 0:
            try:
                await asyncio.sleep(delay)
            except asyncio.CancelledError:
                return

        await updater.add_artifact(
            parts=[Part(text=f'Python SDK server echo: {query}')],
            name='response',
            last_chunk=True,
        )
        await updater.complete()

    def _parse_delay(self, query: str) -> float:
        parts = query.split()
        for i, p in enumerate(parts):
            if p == 'delay' and i + 1 < len(parts):
                try:
                    return float(parts[i + 1])
                except ValueError:
                    return 2.0
        return 0.0


def build_agent_card(host: str, port: int) -> AgentCard:
    return AgentCard(
        name='Python SDK Test Agent',
        description='Deterministic test agent for A2A Forge interoperability.',
        provider=AgentProvider(
            organization='A2A Forge', url='https://example.com'
        ),
        version='1.0.0',
        capabilities=AgentCapabilities(
            streaming=True, push_notifications=False
        ),
        default_input_modes=['text'],
        default_output_modes=['text', 'task-status'],
        skills=[
            AgentSkill(
                id='test_agent',
                name='Test Agent',
                description='Deterministic test agent for interoperability.',
                tags=['test', 'interop'],
                examples=['hello', 'delay 2', 'hold', 'fail', 'crash'],
                input_modes=['text'],
                output_modes=['text', 'task-status'],
            )
        ],
        supported_interfaces=[
            AgentInterface(
                protocol_binding='JSONRPC',
                protocol_version='1.0',
                url=f'http://{host}:{port}/a2a',
            ),
            AgentInterface(
                protocol_binding='HTTP+JSON',
                protocol_version='1.0',
                url=f'http://{host}:{port}/a2a/rest',
            ),
        ],
    )


def create_app(host: str = '127.0.0.1', port: int = 8099) -> FastAPI:
    agent_card = build_agent_card(host, port)

    task_store = InMemoryTaskStore()
    request_handler = DefaultRequestHandler(
        agent_executor=TestExecutor(),
        task_store=task_store,
        agent_card=agent_card,
    )

    jsonrpc_routes = create_jsonrpc_routes(
        request_handler=request_handler,
        rpc_url='/a2a',
    )
    agent_card_routes = create_agent_card_routes(
        agent_card=agent_card,
    )
    app = FastAPI()
    add_a2a_routes_to_fastapi(
        app,
        agent_card_routes=agent_card_routes,
        jsonrpc_routes=jsonrpc_routes,
    )
    return app


async def serve(
    host: str = '127.0.0.1',
    port: int = 8099,
) -> None:
    app = create_app(host, port)
    config = uvicorn.Config(app, host=host, port=port, log_level='info')
    server = uvicorn.Server(config)

    logger.info('Starting Python SDK A2A server on http://%s:%s', host, port)
    logger.info('Agent Card at http://%s:%s/.well-known/agent-card.json', host, port)
    logger.info('JSON-RPC endpoint at http://%s:%s/a2a', host, port)

    await server.serve()


if __name__ == '__main__':
    logging.basicConfig(level=logging.INFO)
    parser = argparse.ArgumentParser(description='Python SDK A2A test server')
    parser.add_argument('--host', default='127.0.0.1')
    parser.add_argument('--port', type=int, default=8099)
    args = parser.parse_args()
    with contextlib.suppress(KeyboardInterrupt):
        asyncio.run(serve(host=args.host, port=args.port))
