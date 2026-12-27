<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Handler;

use A2aForge\Core\A2aError;
use A2aForge\Core\Artifact;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskRecord;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Mezzio\Tests\Support\Requests;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use A2aForge\Mezzio\Tests\Support\SynchronousStreamingDriver;
use A2aForge\Mezzio\VersionNegotiator;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

use function array_column;
use function array_keys;
use function array_unique;

final class JsonRpcHandlerTest extends TestCase
{
    private InMemoryTaskStore $tasks;

    private ScriptedExecutor $executor;

    protected function setUp(): void
    {
        $this->tasks    = new InMemoryTaskStore();
        $this->executor = ScriptedExecutor::ok();
    }

    private function handler(): JsonRpcHandler
    {
        $service = new TaskExecutionService(
            $this->executor,
            $this->tasks,
            null,
            'test-agent',
        );

        return new JsonRpcHandler(
            $service,
            $this->tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
            new StreamFrameTranslator(),
            null,
            new SynchronousStreamingDriver(),
            1,
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function call(string $method, array $params = [], mixed $id = 1): ResponseInterface
    {
        return $this->handler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'method'  => $method,
            'params'  => $params,
        ])));
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function userMessage(string $text = 'hello', array $extra = []): array
    {
        return $extra + ['role' => 'ROLE_USER', 'parts' => [['text' => $text]]];
    }

    #[Test]
    public function sendMessageReturnsAgentMessageForImmediateCompletion(): void
    {
        $response = $this->call('SendMessage', ['message' => self::userMessage('hi')]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('1.0', $response->getHeaderLine(A2aProtocol::HEADER_VERSION));

        $body = Requests::body($response);
        self::assertSame('2.0', $body['jsonrpc']);
        self::assertSame(1, $body['id']);
        self::assertArrayNotHasKey('task', $body['result']);
        self::assertArrayHasKey('message', $body['result']);
        self::assertSame('ROLE_AGENT', $body['result']['message']['role']);
        self::assertSame('answer: hi', $body['result']['message']['parts'][0]['text']);
    }

    #[Test]
    public function sendMessageRejectsAForeignTaskIdWithTaskNotFound(): void
    {
        $response = $this->call('SendMessage', [
            'message' => self::userMessage('hi', [
                'contextId' => 'ctx-x',
                'taskId'    => 'task-x',
            ]),
        ]);

        $body = Requests::body($response);

        // Spec 3.4.2 (CORE-MULTI-004): a client-supplied taskId that does
        // not correspond to an existing task MUST yield TaskNotFoundError,
        // not a silently created new task under that id.
        self::assertSame(-32001, $body['error']['code']);
        self::assertSame('TASK_NOT_FOUND', $body['error']['data'][0]['reason']);
        self::assertSame('task-x', $body['error']['data'][0]['metadata']['taskId']);
    }

    #[Test]
    public function sendMessageReusesATaskIdThatAlreadyExists(): void
    {
        $this->tasks->create('task-known', 'ctx-x', 'test-agent', 'hi');
        $this->tasks->transition('task-known', TaskState::Working);
        $this->tasks->transition('task-known', TaskState::InputRequired);

        $response = $this->call('SendMessage', [
            'message' => self::userMessage('more', [
                'contextId' => 'ctx-x',
                'taskId'    => 'task-known',
            ]),
        ]);

        $message = Requests::body($response)['result']['message'];

        // A known task id is a reference to existing work, so it is honoured.
        self::assertSame('task-known', $message['taskId']);
    }

    #[Test]
    public function newMessageWithoutContextIdGetsGeneratedContextId(): void
    {
        // CORE-MULTI-001 + CORE-MULTI-001a: server generates contextId when
        // not provided; generated value appears in the response.
        $response = $this->call('SendMessage', ['message' => self::userMessage('hi')]);

        $body = Requests::body($response);
        self::assertArrayHasKey('message', $body['result']);
        $contextId = $body['result']['message']['contextId'] ?? null;
        self::assertIsString($contextId);
        self::assertNotSame('', $contextId);
    }

    #[Test]
    public function clientSuppliedContextIdIsPreserved(): void
    {
        // CORE-MULTI-002: client-supplied contextId is accepted and preserved.
        $response = $this->call('SendMessage', [
            'message' => self::userMessage('hi', ['contextId' => 'ctx-client']),
        ]);

        $body = Requests::body($response);
        self::assertSame('ctx-client', $body['result']['message']['contextId']);
    }

    #[Test]
    public function newlyCreatedTasksReceiveUniqueTaskIds(): void
    {
        // CORE-MULTI-003: each new task gets a unique taskId.
        $r1 = $this->call('SendMessage', ['message' => self::userMessage('first', ['messageId' => 'msg-1'])]);
        $r2 = $this->call('SendMessage', ['message' => self::userMessage('second', ['messageId' => 'msg-2'])]);

        $id1 = Requests::body($r1)['result']['message']['taskId'] ?? null;
        $id2 = Requests::body($r2)['result']['message']['taskId'] ?? null;

        self::assertIsString($id1);
        self::assertIsString($id2);
        self::assertNotSame($id1, $id2);
    }

    #[Test]
    public function mismatchingContextIdIsRejected(): void
    {
        // CORE-MULTI-006: a contextId that does not match the existing task is rejected.
        $this->tasks->create('task-known', 'ctx-stored', 'test-agent', 'hi');

        $response = $this->call('SendMessage', [
            'message' => self::userMessage('more', [
                'contextId' => 'ctx-wrong',
                'taskId'    => 'task-known',
            ]),
        ]);

        $body = Requests::body($response);
        self::assertArrayHasKey('error', $body);
        self::assertSame(-32602, $body["error"]["code"] ?? null);
    }

    #[Test]
    public function failedAgentRunProducesFailedTaskWithoutThrowing(): void
    {
        $this->executor = ScriptedExecutor::failed();

        $response = $this->call('SendMessage', ['message' => self::userMessage()]);

        $body = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('TASK_STATE_FAILED', $body['result']['task']['status']['state']);
        self::assertSame('boom', $body['result']['task']['status']['message']['parts'][0]['text']);
    }

    #[Test]
    public function sendStreamingMessageReturnsOrderedFrames(): void
    {
        $response = $this->call('SendStreamingMessage', ['message' => self::userMessage('hi')], 'req-42');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $envelopes = Requests::sseFrames($response);
        $frames    = [];
        foreach ($envelopes as $envelope) {
            self::assertSame('2.0', $envelope['jsonrpc']);
            self::assertSame('req-42', $envelope['id'], 'request id must be preserved on every frame');
            self::assertArrayNotHasKey('stream', $envelope['result'], 'streaming result must be a single StreamResponse, not a buffered array');
            $frames[] = $envelope['result'];
        }

        self::assertSame(['task'], array_keys($frames[0]));
        self::assertSame('TASK_STATE_SUBMITTED', $frames[0]['task']['status']['state']);
        self::assertSame('TASK_STATE_WORKING', $frames[1]['statusUpdate']['status']['state']);
        self::assertSame('answer: hi', $frames[2]['statusUpdate']['status']['message']['parts'][0]['text']);
        self::assertSame('TASK_STATE_COMPLETED', $frames[3]['statusUpdate']['status']['state']);
        // No non-spec 'final' flag on statusUpdate (spec 4.2.1); the terminal
        // state is conveyed by the status itself.
        self::assertArrayNotHasKey('final', $frames[3]['statusUpdate']);
    }

    #[Test]
    public function subscribeToTaskMissingIdIsInvalidParams(): void
    {
        $body = Requests::body($this->call('SubscribeToTask', []));

        self::assertSame(-32602, $body['error']['code']);
    }

    #[Test]
    public function subscribeToMissingTaskIsTaskNotFound(): void
    {
        $body = Requests::body($this->call('SubscribeToTask', ['id' => 'no-such-task']));

        self::assertSame(-32001, $body['error']['code']);
    }

    #[Test]
    public function subscribeToMissingTaskReturnsCanonicalJsonRpcErrorStructure(): void
    {
        // Spec 3.1.6 / 3.4.2 (STREAM-SUB-004): the JSON-RPC binding must
        // return the canonical TaskNotFoundError shape (-32001, ErrorInfo
        // detail with reason TASK_NOT_FOUND) and must not establish an SSE
        // stream for a non-existent task.
        $response = $this->call('SubscribeToTask', ['id' => 'no-such-task'], 'sub-req-1');
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertNotSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('2.0', $body['jsonrpc']);
        self::assertSame('sub-req-1', $body['id']);
        self::assertSame(-32001, $body['error']['code']);
        self::assertIsString($body['error']['message']);
        self::assertNotEmpty($body['error']['message']);
        self::assertIsArray($body['error']['data']);
        self::assertNotEmpty($body['error']['data']);

        $detail = $body['error']['data'][0];
        self::assertSame(A2aError::ERROR_INFO_TYPE, $detail['@type']);
        self::assertSame('TASK_NOT_FOUND', $detail['reason']);
        self::assertSame(A2aError::ERROR_DOMAIN, $detail['domain']);
        self::assertSame(['taskId' => 'no-such-task'], $detail['metadata']);
    }

    #[Test]
    public function subscribeToMissingTaskEstablishesNoSubscription(): void
    {
        // No task should be created or modified by a failed subscription.
        $countBefore = count($this->tasks->all());

        $response = $this->call('SubscribeToTask', ['id' => 'ghost-task']);
        Requests::body($response); // drain

        self::assertSame($countBefore, count($this->tasks->all()));
        self::assertFalse($this->tasks->has('ghost-task'));
    }

    #[Test]
    public function subscribeToTerminalTaskIsUnsupportedOperation(): void
    {
        $sent = Requests::body($this->call('SendMessage', ['message' => self::userMessage()]));
        $id   = $sent['result']['message']['taskId'];

        $response = $this->call('SubscribeToTask', ['id' => $id]);
        $body     = Requests::body($response);

        self::assertSame(-32004, $body['error']['code']);
        self::assertStringNotContainsString('text/event-stream', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function subscribeJoinsAtSnapshotThenTailsLiveEvents(): void
    {
        $this->tasks->create('sub-1', 'ctx-sub', 'test-agent', 'input', 'msg-sub-1');
        $this->tasks->appendEvent('sub-1', new \A2aForge\Core\ExecutionEvent(
            'sub-1',
            'ctx-sub',
            \A2aForge\Core\ExecutionEventType::StateChanged,
            state: TaskState::Working,
        ));
        $this->tasks->transition('sub-1', TaskState::Working);

        $response = $this->call('SubscribeToTask', ['id' => 'sub-1'], 7);
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $first = $response->getBody()->read(8192);
        self::assertStringContainsString('"task"', $first);
        self::assertStringContainsString('TASK_STATE_WORKING', $first);

        $this->tasks->appendEvent('sub-1', new \A2aForge\Core\ExecutionEvent(
            'sub-1',
            'ctx-sub',
            \A2aForge\Core\ExecutionEventType::Message,
            message: \A2aForge\Core\Message::text('live tick', 'ctx-sub'),
        ));
        $this->tasks->appendEvent('sub-1', new \A2aForge\Core\ExecutionEvent(
            'sub-1',
            'ctx-sub',
            \A2aForge\Core\ExecutionEventType::StateChanged,
            state: TaskState::Completed,
        ));
        $this->tasks->transition('sub-1', TaskState::Completed);

        $rest = $response->getBody()->getContents();
        self::assertStringContainsString('live tick', $rest);
        self::assertStringContainsString('TASK_STATE_COMPLETED', $rest);
        self::assertStringContainsString('"id":7', $rest);
    }

    #[Test]
    public function sendStreamingMessageWithoutCursorStoreIsUnsupportedAndCreatesNoTask(): void
    {
        $store   = new \A2aForge\Mezzio\Tests\Support\NonCursorTaskStore();
        $service = new TaskExecutionService($this->executor, $store, null, 'test-agent');
        $handler = new JsonRpcHandler(
            $service,
            $store,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
        );

        $response = $handler->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'SendStreamingMessage',
            'params'  => ['message' => self::userMessage('hi')],
        ])));

        $body = Requests::body($response);
        self::assertSame(-32004, $body['error']['code']);
        self::assertSame([], $store->all(), 'no orphan task may be created when streaming is unavailable');
    }

    #[Test]
    public function getTaskReturnsAPreviouslyStoredTask(): void
    {
        $sent = Requests::body($this->call('SendMessage', ['message' => self::userMessage()]));
        $id   = $sent['result']['message']['taskId'];

        $body = Requests::body($this->call('GetTask', ['id' => $id]));

        self::assertSame($id, $body['result']['id']);
    }

    #[Test]
    public function listTasksReturnsTheSpecificationResponseShape(): void
    {
        $this->call('SendMessage', ['message' => self::userMessage()]);

        $body = Requests::body($this->call('ListTasks'));

        self::assertCount(1, $body['result']['tasks']);
        self::assertSame(1, $body['result']['totalSize']);
        self::assertSame(50, $body['result']['pageSize']);
        self::assertSame('', $body['result']['nextPageToken']);
    }

    #[Test]
    public function cancelTaskIsRejectedAsNotCancelable(): void
    {
        $sent = Requests::body($this->call('SendMessage', ['message' => self::userMessage()]));
        $id   = $sent['result']['message']['taskId'];

        $response = $this->call('CancelTask', ['id' => $id]);
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32002, $body['error']['code']);
    }

    #[Test]
    public function extendedAgentCardNotSupportedReturnsUnsupportedOperation(): void
    {
        $response = $this->call('GetExtendedAgentCard');
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        // Spec 3.3.4 (CORE-CAP-003): the harness card advertises
        // extendedAgentCard=false, so GetExtendedAgentCard MUST return
        // UnsupportedOperationError (-32004), not ExtendedAgentCardNotConfigured
        // (-32007, which is reserved for "declared supported but not configured").
        self::assertSame(-32004, $body['error']['code']);
    }

    #[Test]
    public function unknownMethodReturnsMethodNotFound(): void
    {
        $response = $this->call('Nope');
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32601, $body['error']['code']);
        self::assertSame(1, $body['id']);
    }

    #[Test]
    public function malformedJsonReturnsParseError(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc('{broken'));
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32700, $body['error']['code']);
        self::assertNull($body['id']);
    }

    #[Test]
    public function emptyBodyReturnsParseError(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc(''));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32700, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function nonObjectJsonReturnsParseError(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc('"just a string"'));

        self::assertSame(-32700, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function missingMethodIsAnInvalidRequest(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
        ])));

        self::assertSame(-32600, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function wrongJsonRpcVersionIsRejected(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '1.0',
            'id'      => 1,
            'method'  => 'ListTasks',
        ])));

        self::assertSame(-32600, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function unsupportedProtocolVersionIsRejectedBeforeDispatch(): void
    {
        $response = $this->handler()->handle(
            Requests::jsonRpc(Requests::json([
                'jsonrpc' => '2.0',
                'id'      => 1,
                'method'  => 'SendMessage',
            ]), version: '0.3'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32009, Requests::body($response)['error']['code']);
        self::assertSame(0, $this->executor->runCount);
    }

    #[Test]
    public function versionlessProtocolRequestIsRejectedBeforeDispatch(): void
    {
        // Actual protocol operations keep enforcing strict version negotiation:
        // a request without an A2A-Version is rejected before the executor runs.
        // JSON-RPC over HTTP carries the error in the body with HTTP 200
        // (spec 9.5), consistent with unsupportedProtocolVersionIsRejectedBeforeDispatch.
        $request = Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'SendMessage',
        ]))->withoutHeader(A2aProtocol::HEADER_VERSION);

        self::assertFalse($request->hasHeader(A2aProtocol::HEADER_VERSION));

        $response = $this->handler()->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32009, Requests::body($response)['error']['code']);
        self::assertSame(0, $this->executor->runCount);
    }

    #[Test]
    public function missingMessageIsInvalidParams(): void
    {
        $response = $this->call('SendMessage', []);

        self::assertSame(-32602, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function nonUserRoleIsInvalidParams(): void
    {
        $response = $this->call('SendMessage', [
            'message' => [
                'role'  => 'ROLE_AGENT',
                'parts' => [['text' => 'hi']],
            ],
        ]);

        self::assertSame(-32602, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function getTaskWithoutIdIsInvalidParams(): void
    {
        self::assertSame(-32602, Requests::body($this->call('GetTask'))['error']['code']);
        self::assertSame(-32602, Requests::body($this->call('GetTask', ['id' => '']))['error']['code']);
        self::assertSame(-32602, Requests::body($this->call('GetTask', ['id' => 42]))['error']['code']);
    }

    #[Test]
    public function cancelTaskWithoutIdIsInvalidParams(): void
    {
        self::assertSame(-32602, Requests::body($this->call('CancelTask'))['error']['code']);
    }

    #[Test]
    public function missingTaskErrorDataIsCanonicalErrorInfoArray(): void
    {
        $response = $this->call('GetTask', ['id' => 'missing-task']);
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32001, $body['error']['code']);
        self::assertIsString($body['error']['message']);
        self::assertNotEmpty($body['error']['message']);
        self::assertIsArray($body['error']['data']);
        self::assertNotEmpty($body['error']['data']);

        $detail = $body['error']['data'][0];
        self::assertSame(A2aError::ERROR_INFO_TYPE, $detail['@type']);
        self::assertSame('TASK_NOT_FOUND', $detail['reason']);
        self::assertSame(A2aError::ERROR_DOMAIN, $detail['domain']);
        self::assertSame(['taskId' => 'missing-task'], $detail['metadata']);
    }

    #[Test]
    public function nonCancelableTaskErrorDataIsCanonicalErrorInfoArray(): void
    {
        $sent = Requests::body($this->call('SendMessage', ['message' => self::userMessage()]));
        $id   = $sent['result']['message']['taskId'];

        $response = $this->call('CancelTask', ['id' => $id]);
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32002, $body['error']['code']);
        self::assertIsArray($body['error']['data']);
        self::assertNotEmpty($body['error']['data']);

        $detail = $body['error']['data'][0];
        self::assertSame(A2aError::ERROR_INFO_TYPE, $detail['@type']);
        self::assertSame('TASK_NOT_CANCELABLE', $detail['reason']);
        self::assertSame(A2aError::ERROR_DOMAIN, $detail['domain']);
        self::assertSame(['taskId' => $id], $detail['metadata']);
    }

    #[Test]
    public function unsupportedOperationErrorDataIsCanonicalErrorInfoArray(): void
    {
        $response = $this->call('GetExtendedAgentCard');
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32004, $body['error']['code']);
        self::assertIsArray($body['error']['data']);
        self::assertNotEmpty($body['error']['data']);

        $detail = $body['error']['data'][0];
        self::assertSame(A2aError::ERROR_INFO_TYPE, $detail['@type']);
        self::assertSame('UNSUPPORTED_OPERATION', $detail['reason']);
        self::assertSame(A2aError::ERROR_DOMAIN, $detail['domain']);
    }

    #[Test]
    public function standardJsonRpcErrorDataIsEmptyArray(): void
    {
        // Standard JSON-RPC errors (-32700 to -32603) do not carry A2A
        // ErrorInfo reasons; their data array is empty.
        $response = $this->handler()->handle(Requests::jsonRpc('{broken'));
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32700, $body['error']['code']);
        self::assertSame([], $body['error']['data']);
    }

    #[Test]
    public function invalidRequestErrorDataIsEmptyArray(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
        ])));
        $body = Requests::body($response);

        self::assertSame(-32600, $body['error']['code']);
        self::assertSame([], $body['error']['data']);
    }

    #[Test]
    public function methodNotFoundErrorDataIsEmptyArray(): void
    {
        $response = $this->call('Nope');
        $body     = Requests::body($response);

        self::assertSame(-32601, $body['error']['code']);
        self::assertSame([], $body['error']['data']);
    }

    #[Test]
    public function invalidParamsErrorDataIsEmptyArray(): void
    {
        self::assertSame([], Requests::body($this->call('GetTask'))['error']['data']);
    }

    #[Test]
    public function getUnknownTaskReturnsNotFound(): void
    {
        $response = $this->call('GetTask', ['id' => 'unknown']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32001, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function cancelUnknownTaskReturnsNotFound(): void
    {
        self::assertSame(-32001, Requests::body($this->call('CancelTask', ['id' => 'unknown']))['error']['code']);
    }

    #[Test]
    public function nonTextPartIsContentTypeNotSupported(): void
    {
        $response = $this->call('SendMessage', [
            'message' => [
                'role'  => 'ROLE_USER',
                'parts' => [['raw' => 'aGk=', 'mediaType' => 'image/png']],
            ],
        ]);
        $body     = Requests::body($response);

        self::assertSame(-32005, $body['error']['code']);
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function stringRequestIdIsEchoedBack(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 'abc-123',
            'method'  => 'ListTasks',
        ])));

        self::assertSame('abc-123', Requests::body($response)['id']);
    }

    #[Test]
    public function missingOrNullIdBecomesNullInTheResponse(): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'method'  => 'ListTasks',
        ])));

        self::assertNull(Requests::body($response)['id']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidParamsPayloadProvider(): iterable
    {
        yield 'params not an array' => [['params' => 'nope']];
        yield 'params null' => [['params' => null]];
    }

    #[Test]
    #[DataProvider('invalidParamsPayloadProvider')]
    public function nonArrayParamsIsTreatedAsEmpty(array $envelope): void
    {
        $response = $this->handler()->handle(Requests::jsonRpc(Requests::json($envelope + [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'ListTasks',
        ])));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function agentExceptionBecomesAFailedTask(): void
    {
        // E2 §2.2: an executor failure on the synchronous path is persisted
        // as a Failed task and returned as its result; run() does not throw
        // for executor failures (persistence failures still propagate).
        $this->executor = ScriptedExecutor::throwing();

        $response = $this->call('SendMessage', ['message' => self::userMessage()]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('TASK_STATE_FAILED', Requests::body($response)['result']['task']['status']['state']);
    }

    #[Test]
    public function storedTaskIsRetainedAfterSendMessage(): void
    {
        $this->call('SendMessage', ['message' => self::userMessage()]);

        self::assertCount(1, $this->tasks->all());
        $this->assertInstanceOf(TaskRecord::class, $this->tasks->all()[0]);
        self::assertSame(1, $this->executor->runCount);
    }

    #[Test]
    public function sendMessageWithReturnImmediatelyDoesNotRunTheAgent(): void
    {
        $response = $this->call('SendMessage', [
            'message'       => self::userMessage(),
            'configuration' => ['returnImmediately' => true],
        ]);

        $task = Requests::body($response)['result']['task'];

        // Submitted, not answered: the worker will pick this up.
        self::assertSame('TASK_STATE_SUBMITTED', $task['status']['state']);
        self::assertArrayNotHasKey('artifacts', $task);
        self::assertSame(0, $this->executor->runCount);
    }

    #[Test]
    public function returnImmediatelyFalseStillBlocks(): void
    {
        $response = $this->call('SendMessage', [
            'message'       => self::userMessage(),
            'configuration' => ['returnImmediately' => false],
        ]);

        $body = Requests::body($response);
        $message = $body['result']['message'];

        self::assertArrayNotHasKey('task', $body['result']);
        self::assertSame('ROLE_AGENT', $message['role']);
        self::assertSame(1, $this->executor->runCount);
    }

    #[Test]
    public function aRetriedSubmitReturnsTheSameTask(): void
    {
        $params = [
            'message'       => self::userMessage('hi', ['messageId' => 'msg-7']),
            'configuration' => ['returnImmediately' => true],
        ];

        $first  = Requests::body($this->call('SendMessage', $params));
        $second = Requests::body($this->call('SendMessage', $params));

        self::assertSame(
            $first['result']['task']['id'],
            $second['result']['task']['id'],
        );
        self::assertCount(1, $this->tasks->all());
    }

    #[Test]
    public function anUnclaimedSubmittedTaskIsCanceledImmediately(): void
    {
        $submitted = Requests::body($this->call('SendMessage', [
            'message'       => self::userMessage(),
            'configuration' => ['returnImmediately' => true],
        ]));
        $id        = $submitted['result']['task']['id'];

        $body = Requests::body($this->call('CancelTask', ['id' => $id]));

        self::assertSame('TASK_STATE_CANCELED', $body['result']['status']['state']);
    }

    #[Test]
    public function aRunningTaskIsFlaggedForCancellationAndStaysRunning(): void
    {
        $submitted = Requests::body($this->call('SendMessage', [
            'message'       => self::userMessage(),
            'configuration' => ['returnImmediately' => true],
        ]));
        $id        = $submitted['result']['task']['id'];

        $this->tasks->claimNext('worker-1', 60);

        $body = Requests::body($this->call('CancelTask', ['id' => $id]));

        // Cancellation is best effort: the worker is mid-execution and stops at
        // its next checkpoint.
        self::assertSame('TASK_STATE_WORKING', $body['result']['status']['state']);
        self::assertTrue($this->tasks->isCancelRequested($id));
    }

    #[Test]
    public function cancelingAnUnknownTaskIsNotFound(): void
    {
        $response = $this->call('CancelTask', ['id' => 'ghost']);
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32001, $body['error']['code']);
    }

    #[Test]
    public function pushNotificationConfigMethodsAreRejectedAsNotSupported(): void
    {
        // JSON-RPC binding: the four push-config operations are rejected with
        // PushNotificationNotSupportedError (-32003) in the error object.
        // JSON-RPC carries the error in a 200 response (binding convention);
        // the REST binding maps the same error to HTTP 400.
        $methods = [
            'CreateTaskPushNotificationConfig',
            'GetTaskPushNotificationConfig',
            'ListTaskPushNotificationConfigs',
            'DeleteTaskPushNotificationConfig',
        ];

        foreach ($methods as $method) {
            $response = $this->call($method, ['taskId' => 'task-1', 'id' => 'cfg-1']);
            $body     = Requests::body($response);

            self::assertSame(200, $response->getStatusCode(), $method);
            self::assertSame(-32003, $body['error']['code'], $method);
            self::assertStringContainsString(
                'PUSH_NOTIFICATION_NOT_SUPPORTED',
                (string) json_encode($body),
                $method,
            );
        }
    }

    #[Test]
    public function listTasksOmitsArtifactsWhenIncludeArtifactsIsFalse(): void
    {
        $this->createTaskWithArtifact('task-art', 'ctx-art');

        $body = Requests::body($this->call('ListTasks', [
            'context_id'         => 'ctx-art',
            'include_artifacts' => false,
        ]));

        self::assertArrayNotHasKey('artifacts', $body['result']['tasks'][0]);
        self::assertSame(1, $body['result']['totalSize']);
    }

    #[Test]
    public function listTasksNormalizesArtifactsWhenIncludeArtifactsIsTrue(): void
    {
        $this->createTaskWithArtifact('task-art', 'ctx-art');

        $body = Requests::body($this->call('ListTasks', [
            'context_id'         => 'ctx-art',
            'include_artifacts' => true,
        ]));

        $artifact = $body['result']['tasks'][0]['artifacts'][0];

        self::assertSame('task-art-artifact', $artifact['artifactId']);
        self::assertArrayNotHasKey('description', $artifact);
        self::assertArrayNotHasKey('metadata', $artifact);
        self::assertArrayNotHasKey('filename', $artifact['parts'][0]);
        self::assertArrayNotHasKey('mediaType', $artifact['parts'][0]);
        self::assertArrayNotHasKey('metadata', $artifact['parts'][0]);
    }

    #[Test]
    public function listTasksPaginatesWithACursor(): void
    {
        $this->createTask('task-1', 'ctx');
        $this->createTask('task-2', 'ctx');
        $this->createTask('task-3', 'ctx');

        $first = Requests::body($this->call('ListTasks', ['page_size' => 2]));

        self::assertCount(2, $first['result']['tasks']);
        self::assertSame(3, $first['result']['totalSize']);
        self::assertSame(2, $first['result']['pageSize']);
        self::assertNotSame('', $first['result']['nextPageToken']);

        $second = Requests::body($this->call('ListTasks', [
            'page_size'  => 2,
            'page_token' => $first['result']['nextPageToken'],
        ]));

        self::assertCount(1, $second['result']['tasks']);
        self::assertSame('', $second['result']['nextPageToken']);
        self::assertSame(3, $second['result']['totalSize']);

        $ids = array_column([...$first['result']['tasks'], ...$second['result']['tasks']], 'id');

        self::assertCount(3, array_unique($ids));
    }

    #[Test]
    public function listTasksFiltersByContextAndStatus(): void
    {
        $this->createTask('done-a', 'ctx-a', TaskState::Completed);
        $this->createTask('work-b', 'ctx-b', TaskState::Working);
        $this->createTask('done-b', 'ctx-b', TaskState::Completed);

        $body = Requests::body($this->call('ListTasks', [
            'context_id' => 'ctx-b',
            'status'     => 'TASK_STATE_COMPLETED',
        ]));

        self::assertSame(['done-b'], array_column($body['result']['tasks'], 'id'));
    }

    #[Test]
    public function jsonRpcRejectsUnsupportedContentType(): void
    {
        $request = new ServerRequest([], [], new Uri('http://localhost/a2a'), 'POST', 'php://temp');
        $request->getBody()->write(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'ListTasks',
            'params'  => [],
        ]));
        $request->getBody()->rewind();

        $response = $this->handler()->handle(
            $request->withHeader('Content-Type', 'text/plain')
                ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION),
        );

        self::assertSame(-32005, Requests::body($response)['error']['code']);
    }

    #[Test]
    public function jsonRpcAcceptsJsonWithCharset(): void
    {
        $request = new ServerRequest([], [], new Uri('http://localhost/a2a'), 'POST', 'php://temp');
        $request->getBody()->write(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'ListTasks',
            'params'  => [],
        ]));
        $request->getBody()->rewind();

        $response = $this->handler()->handle(
            $request->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], Requests::body($response)['result']['tasks']);
    }

    private function createTask(
        string $taskId,
        string $contextId,
        TaskState $state = TaskState::Completed,
    ): void {
        $this->tasks->create($taskId, $contextId, 'test-agent', 'hello');

        $this->tasks->saveResult(new ExecutionResult(
            taskId: $taskId,
            contextId: $contextId,
            state: $state,
            messages: [Message::text('done', $contextId, role: 'agent')],
        ), 'test-agent');
    }

    private function createTaskWithArtifact(string $taskId, string $contextId): void
    {
        $this->tasks->create($taskId, $contextId, 'test-agent', 'hello');

        $this->tasks->saveResult(new ExecutionResult(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Completed,
            messages: [Message::text('done', $contextId, role: 'agent')],
            artifacts: [new Artifact(
                artifactId: $taskId . '-artifact',
                parts: [new TextPart('done')],
            )],
        ), 'test-agent');
    }
}
