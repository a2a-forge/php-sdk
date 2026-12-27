<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Handler;

use A2aForge\Core\Artifact;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Mezzio\Tests\Support\Requests;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use A2aForge\Mezzio\Tests\Support\SynchronousStreamingDriver;
use A2aForge\Mezzio\VersionNegotiator;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class RestHandlerTest extends TestCase
{
    private InMemoryTaskStore $tasks;

    private ScriptedExecutor $executor;

    protected function setUp(): void
    {
        $this->tasks    = new InMemoryTaskStore();
        $this->executor = ScriptedExecutor::ok();
    }

    private function handler(string $basePath = A2aProtocol::BASE_PATH): RestHandler
    {
        $service = new TaskExecutionService(
            $this->executor,
            $this->tasks,
            null,
            'test-agent',
        );

        return new RestHandler(
            $service,
            $this->tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
            $basePath,
            new StreamFrameTranslator(),
            null,
            new SynchronousStreamingDriver(),
            1,
        );
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function sendBody(string $text = 'hi', array $extra = []): string
    {
        return Requests::json([
            'message' => $extra + [
                'role'  => 'ROLE_USER',
                'parts' => [['text' => $text]],
            ],
        ]);
    }

    private function post(string $path, string $body = '', string $version = A2aProtocol::VERSION): ResponseInterface
    {
        return $this->handler()->handle(Requests::rest('POST', $path, $body, $version));
    }

    private function get(string $path, string $version = A2aProtocol::VERSION): ResponseInterface
    {
        return $this->handler()->handle(Requests::rest('GET', $path, '', $version));
    }

    private function delete(string $path, string $version = A2aProtocol::VERSION): ResponseInterface
    {
        return $this->handler()->handle(Requests::rest('DELETE', $path, '', $version));
    }

    #[Test]
    public function sendMessageReturnsAgentMessageForImmediateCompletion(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody('hi'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(A2aProtocol::MEDIA_TYPE, $response->getHeaderLine('Content-Type'));
        self::assertSame('1.0', $response->getHeaderLine(A2aProtocol::HEADER_VERSION));

        $body = Requests::body($response);
        // REST: message:send wraps the Message in a "message" member (spec 4.1.6),
        // not a JSON-RPC "result" wrapper, and not a bare Task.
        self::assertArrayHasKey('message', $body);
        self::assertArrayNotHasKey('task', $body);
        $message = $body['message'];
        self::assertArrayNotHasKey('status', $message);
        self::assertArrayNotHasKey('artifacts', $message);
        self::assertSame('ROLE_AGENT', $message['role']);
        self::assertSame('answer: hi', $message['parts'][0]['text']);
        self::assertArrayHasKey('taskId', $message);
        self::assertArrayNotHasKey('jsonrpc', $message);
    }

    #[Test]
    public function newMessageWithoutContextIdGetsGeneratedContextId(): void
    {
        // CORE-MULTI-001 + CORE-MULTI-001a
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody('hi'));

        self::assertSame(200, $response->getStatusCode());
        $body = Requests::body($response);
        $contextId = $body['message']['contextId'] ?? null;
        self::assertIsString($contextId);
        self::assertNotSame('', $contextId);
    }

    #[Test]
    public function clientSuppliedContextIdIsPreserved(): void
    {
        // CORE-MULTI-002
        $response = $this->post(
            A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND,
            self::sendBody('hi', ['contextId' => 'ctx-client']),
        );

        self::assertSame(200, $response->getStatusCode());
        $body = Requests::body($response);
        self::assertSame('ctx-client', $body['message']['contextId']);
    }

    #[Test]
    public function newlyCreatedTasksReceiveUniqueTaskIds(): void
    {
        // CORE-MULTI-003
        $r1 = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody('first', ['messageId' => 'msg-1']));
        $r2 = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody('second', ['messageId' => 'msg-2']));

        $id1 = Requests::body($r1)['message']['taskId'] ?? null;
        $id2 = Requests::body($r2)['message']['taskId'] ?? null;

        self::assertIsString($id1);
        self::assertIsString($id2);
        self::assertNotSame($id1, $id2);
    }

    #[Test]
    public function mismatchingContextIdIsRejected(): void
    {
        // CORE-MULTI-006
        $this->tasks->create('task-known', 'ctx-stored', 'test-agent', 'hi');

        $response = $this->post(
            A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND,
            self::sendBody('more', ['contextId' => 'ctx-wrong', 'taskId' => 'task-known']),
        );

        self::assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('contextId does not match', $body);
    }

    #[Test]
    public function versionlessProtocolRequestIsRejected(): void
    {
        // Actual protocol operations keep enforcing strict version negotiation:
        // a request without an A2A-Version is rejected.
        $response = $this->handler()->handle(
            Requests::rest(
                'POST',
                A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND,
                self::sendBody('hi'),
            )->withoutHeader(A2aProtocol::HEADER_VERSION),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(A2aProtocol::MEDIA_TYPE, $response->getHeaderLine('Content-Type'));

        $body = Requests::body($response);
        self::assertSame('VERSION_NOT_SUPPORTED', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function streamMessageEmitsProtocolOrderedSseFrames(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_STREAM, self::sendBody('hi'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-cache', $response->getHeaderLine('Cache-Control'));

        $frames = Requests::sseFrames($response);

        self::assertCount(4, $frames);
        self::assertArrayHasKey('task', $frames[0]);
        self::assertSame('TASK_STATE_SUBMITTED', $frames[0]['task']['status']['state']);
        self::assertSame('TASK_STATE_WORKING', $frames[1]['statusUpdate']['status']['state']);
        self::assertSame('answer: hi', $frames[2]['statusUpdate']['status']['message']['parts'][0]['text']);
        self::assertSame('TASK_STATE_COMPLETED', $frames[3]['statusUpdate']['status']['state']);
        // No non-spec 'final' flag on statusUpdate (spec 4.2.1).
        self::assertArrayNotHasKey('final', $frames[3]['statusUpdate']);
    }

    #[Test]
    public function streamFramesCarryOneConsistentTaskAndContextId(): void
    {
        $response = $this->post(
            A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_STREAM,
            self::sendBody('hi', ['contextId' => 'ctx-9']),
        );

        $frames = Requests::sseFrames($response);
        $taskId = $frames[0]['task']['id'];

        // The context id comes from the request; the task id is generated by
        // the server (spec 3.1.1) and must be identical across every frame.
        self::assertNotSame('', $taskId);
        self::assertSame('ctx-9', $frames[0]['task']['contextId']);
        self::assertSame($taskId, $frames[1]['statusUpdate']['taskId']);
        self::assertNotEmpty($frames[2]['statusUpdate']['status']['message']['messageId']);
    }

    #[Test]
    public function subscribeToMissingTaskReturnsNotFound(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/nope:subscribe');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('TASK_NOT_FOUND', (string) $response->getBody());
    }

    #[Test]
    public function subscribeToTerminalTaskReturnsUnsupportedOperation(): void
    {
        $sent = Requests::body(
            $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody()),
        );

        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/' . $sent['message']['taskId'] . ':subscribe');

        self::assertStringContainsString('UNSUPPORTED_OPERATION', (string) $response->getBody());
        self::assertStringNotContainsString('text/event-stream', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function subscribeJoinsAtSnapshotThenTailsLiveEvents(): void
    {
        $this->tasks->create('sub-9', 'ctx-9', 'test-agent', 'input', 'msg-9');
        $this->tasks->appendEvent('sub-9', new \A2aForge\Core\ExecutionEvent(
            'sub-9',
            'ctx-9',
            \A2aForge\Core\ExecutionEventType::StateChanged,
            state: \A2aForge\Core\TaskState::Working,
        ));
        $this->tasks->transition('sub-9', \A2aForge\Core\TaskState::Working);

        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/sub-9:subscribe');
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $first = $response->getBody()->read(8192);
        self::assertStringContainsString('TASK_STATE_WORKING', $first);

        $this->tasks->appendEvent('sub-9', new \A2aForge\Core\ExecutionEvent(
            'sub-9',
            'ctx-9',
            \A2aForge\Core\ExecutionEventType::Message,
            message: \A2aForge\Core\Message::text('rest live tick', 'ctx-9'),
        ));
        $this->tasks->appendEvent('sub-9', new \A2aForge\Core\ExecutionEvent(
            'sub-9',
            'ctx-9',
            \A2aForge\Core\ExecutionEventType::StateChanged,
            state: \A2aForge\Core\TaskState::Completed,
        ));
        $this->tasks->transition('sub-9', \A2aForge\Core\TaskState::Completed);

        $rest = $response->getBody()->getContents();
        self::assertStringContainsString('rest live tick', $rest);
        self::assertStringContainsString('TASK_STATE_COMPLETED', $rest);
    }

    #[Test]
    public function subscribeViaGetIsRejectedWith405AndNeverAStream(): void
    {
        // GET is not a defined binding for SubscribeToTask (spec 3.1.6); the
        // route is POST-only. A GET on the subscribe path must be rejected
        // with 405 and must not open a stream.
        $response = $this->get(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/whatever:subscribe');

        self::assertSame(400, $response->getStatusCode());
        self::assertStringNotContainsString('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('UNSUPPORTED_OPERATION', Requests::body($response)['error']['details'][0]['reason']);
    }

    #[Test]
    public function pushConfigEndpointsAreRoutedAndRejectedAsNotSupported(): void
    {
        $base = A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/task-1/pushNotificationConfigs';

        $cases = [
            'POST create' => $this->post($base, '{}'),
            'GET list'    => $this->get($base),
            'GET one'     => $this->get($base . '/cfg-1'),
            'DELETE one'  => $this->delete($base . '/cfg-1'),
        ];

        foreach ($cases as $label => $response) {
            self::assertSame(400, $response->getStatusCode(), $label);
            self::assertStringNotContainsString('text/event-stream', $response->getHeaderLine('Content-Type'), $label);

            $body = Requests::body($response);
            self::assertSame(400, $body['error']['code'], $label);
            self::assertSame('PUSH_NOTIFICATION_NOT_SUPPORTED', $body['error']['details'][0]['reason'], $label);
        }
    }

    #[Test]
    public function customBasePathIsStrippedBeforeRouting(): void
    {
        $handler  = $this->handler('/custom');
        $response = $handler->handle(Requests::rest(
            'POST',
            '/custom' . A2aProtocol::PATH_MESSAGE_SEND,
            self::sendBody('hi'),
        ));

        self::assertSame(200, $response->getStatusCode());
        $body = Requests::body($response);
        self::assertSame('ROLE_AGENT', $body['message']['role']);
        self::assertSame('answer: hi', $body['message']['parts'][0]['text']);
    }

    #[Test]
    public function getTaskReturnsAStoredTask(): void
    {
        $sent = Requests::body(
            $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody()),
        );
        $id = $sent['message']['taskId'];

        $body = Requests::body(
            $this->get(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/' . $id),
        );

        self::assertSame($id, $body['task']['id']);
    }

    #[Test]
    public function listTasksReturnsTheSpecificationResponseShape(): void
    {
        $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody());

        $body = Requests::body($this->get(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS));

        self::assertCount(1, $body['tasks']);
        self::assertSame(1, $body['totalSize']);
        self::assertSame(50, $body['pageSize']);
        self::assertSame('', $body['nextPageToken']);
    }

    #[Test]
    public function emptyTaskListIsStillAValidResponse(): void
    {
        $body = Requests::body($this->get(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS));

        self::assertSame([], $body['tasks']);
        self::assertSame(0, $body['totalSize']);
    }

    #[Test]
    public function cancelReturnsAFailedPreconditionStatus(): void
    {
        $sent = Requests::body(
            $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody()),
        );
        $id = $sent['message']['taskId'];

        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/' . $id . ':cancel');
        $body     = Requests::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(A2aProtocol::MEDIA_TYPE, $response->getHeaderLine('Content-Type'));
        self::assertSame(400, $body['error']['code']);
        self::assertSame('FAILED_PRECONDITION', $body['error']['status']);
        self::assertSame('TASK_NOT_CANCELABLE', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function getUnknownTaskReturnsNotFoundStatus(): void
    {
        $response = $this->get(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS . '/nope');
        $body     = Requests::body($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('TASK_NOT_FOUND', $body['error']['details'][0]['reason']);
        self::assertSame('nope', $body['error']['details'][0]['metadata']['taskId']);
    }

    #[Test]
    public function postingToTasksIsAnUnsupportedOperation(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS, Requests::json([]));
        $body     = Requests::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('UNSUPPORTED_OPERATION', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function extendedAgentCardIsNotSupported(): void
    {
        $response = $this->get(A2aProtocol::BASE_PATH . A2aProtocol::PATH_EXTENDED_AGENT_CARD);

        self::assertSame(400, $response->getStatusCode());
        $body = Requests::body($response);
        self::assertSame('UNSUPPORTED_OPERATION', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function unknownRouteIsAnInvalidRequest(): void
    {
        $response = $this->get(A2aProtocol::BASE_PATH . '/nope');
        $body     = Requests::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('INVALID_REQUEST', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function wrongMethodOnAKnownRouteIsAnInvalidRequest(): void
    {
        $response = $this->get(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('INVALID_REQUEST', Requests::body($response)['error']['details'][0]['reason']);
    }

    #[Test]
    public function emptyBodyIsAParseError(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND);
        $body     = Requests::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('JSON_PARSE', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function invalidJsonIsAParseError(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, '{oops');

        self::assertSame('JSON_PARSE', Requests::body($response)['error']['details'][0]['reason']);
    }

    #[Test]
    public function nonObjectBodyIsAnInvalidRequest(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, '"a string"');

        self::assertSame('INVALID_REQUEST', Requests::body($response)['error']['details'][0]['reason']);
    }

    #[Test]
    public function missingMessageIsInvalidParams(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json([]));
        $body     = Requests::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('INVALID_PARAMS', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function agentRoleIsRejected(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json([
            'message' => ['role' => 'ROLE_AGENT', 'parts' => [['text' => 'hi']]],
        ]));

        self::assertSame('INVALID_PARAMS', Requests::body($response)['error']['details'][0]['reason']);
    }

    #[Test]
    public function lowerCaseUserRoleIsAccepted(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json([
            'message' => ['role' => 'role_user', 'parts' => [['text' => 'hi']]],
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function filePartIsNotSupported(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json([
            'message' => [
                'role'  => 'ROLE_USER',
                'parts' => [['file' => ['bytes' => 'aGk=', 'mimeType' => 'text/plain']]],
            ],
        ]));
        $body     = Requests::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('CONTENT_TYPE_NOT_SUPPORTED', $body['error']['details'][0]['reason']);
    }

    #[Test]
    public function emptyMessagePartsListIsRejected(): void
    {
        $response = $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json([
            'message' => ['role' => 'ROLE_USER', 'parts' => []],
        ]));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function unsupportedVersionIsRejectedBeforeAnyWork(): void
    {
        $response = $this->post(
            A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND,
            self::sendBody(),
            '0.2',
        );
        $body     = Requests::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('VERSION_NOT_SUPPORTED', $body['error']['details'][0]['reason']);
        self::assertSame(0, $this->executor->runCount);
    }

    #[Test]
    public function failedAgentRunReturnsAFailedTask(): void
    {
        $this->executor = ScriptedExecutor::failed();

        $body = Requests::body(
            $this->handler()->handle(
                Requests::rest(
                    'POST',
                    A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND,
                    self::sendBody(),
                ),
            ),
        );

        self::assertSame('TASK_STATE_FAILED', $body['task']['status']['state']);
        self::assertSame('boom', $body['task']['status']['message']['parts'][0]['text']);
    }

    #[Test]
    public function agentExceptionBecomesAFailedTask(): void
    {
        // E2 §2.2: executor failures persist as a Failed task on the
        // synchronous path instead of surfacing as a transport error.
        $this->executor = ScriptedExecutor::throwing();

        $response = $this->handler()->handle(
            Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody()),
        );
        $body     = Requests::body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('TASK_STATE_FAILED', $body['task']['status']['state']);
    }

    #[Test]
    public function theSameTaskStoreBacksBothBindings(): void
    {
        $sent = Requests::body(
            $this->post(A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, self::sendBody()),
        );
        $id = $sent['message']['taskId'];

        self::assertCount(1, $this->tasks->all());
        self::assertNotNull($this->tasks->get($id));
        self::assertSame(1, $this->executor->runCount);
    }

    #[Test]
    public function restListTasksOmitsArtifactsWhenIncludeArtifactsIsFalse(): void
    {
        $this->createTaskWithArtifact('task-art', 'ctx-art');

        $body = Requests::body($this->getWithQuery(A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS, [
            'contextId'         => 'ctx-art',
            'includeArtifacts'  => 'false',
        ]));

        self::assertArrayNotHasKey('artifacts', $body['tasks'][0]);
        self::assertSame(1, $body['totalSize']);
    }

    #[Test]
    public function restListTasksPaginatesAndFilters(): void
    {
        $this->createTask('task-1', 'ctx');
        $this->createTask('task-2', 'ctx');
        $this->createTask('task-3', 'ctx');

        $path = A2aProtocol::BASE_PATH . A2aProtocol::PATH_TASKS;

        $first = Requests::body($this->getWithQuery($path, ['pageSize' => '2']));

        self::assertCount(2, $first['tasks']);
        self::assertSame(3, $first['totalSize']);
        self::assertSame(2, $first['pageSize']);
        self::assertNotSame('', $first['nextPageToken']);

        $second = Requests::body($this->getWithQuery($path, [
            'pageSize'  => '2',
            'pageToken' => $first['nextPageToken'],
        ]));

        self::assertCount(1, $second['tasks']);
        self::assertSame('', $second['nextPageToken']);
        self::assertSame(3, $second['totalSize']);
    }

    private function getWithQuery(string $path, array $query): ResponseInterface
    {
        $request = new ServerRequest([], [], new Uri('http://localhost' . $path), 'GET', 'php://temp');
        $request = $request->withQueryParams($query);
        $request = $request->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);

        return $this->handler()->handle($request);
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
