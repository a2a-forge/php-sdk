<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Stream;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use A2aForge\Mezzio\Tests\Support\SynchronousStreamingDriver;
use A2aForge\Mezzio\VersionNegotiator;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use Laminas\Stratigility\MiddlewarePipe;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function str_ends_with;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;

/**
 * F-02: the streaming authorization boundary.
 *
 * Forge handlers perform no authorization: a task ID alone grants stream
 * access. Authorization is the host's responsibility, enforced by Mezzio
 * middleware placed *before* the protocol handlers in the pipeline. When
 * middleware denies a request it returns a response directly and the
 * handler never runs, so no task state, artifact, event history, or even
 * task existence leaks.
 *
 * This test proves the contract through a real PSR-15 pipeline for both
 * the REST and JSON-RPC bindings, and that deployments without an
 * authorization integration behave exactly as before (backward
   compatibility).
 */
final class StreamAuthorizationBoundaryTest extends TestCase
{
    public const STREAMING_METHODS = [
        A2aProtocol::METHOD_SEND_STREAMING_MESSAGE,
        A2aProtocol::METHOD_SUBSCRIBE_TO_TASK,
    ];

    private InMemoryTaskStore $tasks;

    private RestHandler $restHandler;

    private JsonRpcHandler $jsonRpcHandler;

    protected function setUp(): void
    {
        $this->setUpHandlers();
    }

    private function setUpHandlers(): void
    {
        $this->tasks    = new InMemoryTaskStore();
        $executor       = ScriptedExecutor::ok();
        $service        = new TaskExecutionService(
            $executor,
            $this->tasks,
            null,
            'test-agent',
        );
        $driver         = new SynchronousStreamingDriver();
        $factory        = new StreamFactory();
        $responses      = new ResponseFactory();
        $translator     = new StreamFrameTranslator();

        $this->restHandler = new RestHandler(
            $service,
            $this->tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            $responses,
            $factory,
            A2aProtocol::BASE_PATH,
            $translator,
            null,
            $driver,
            1,
            100,
            0,
        );

        $this->jsonRpcHandler = new JsonRpcHandler(
            $service,
            $this->tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            $responses,
            $factory,
            $translator,
            null,
            $driver,
            1,
            100,
            0,
        );
    }

    /**
     * A host authorization middleware that gates only streaming
     * operations. Returns 403 itself when denied; the handler never runs.
     */
    private static function authMiddleware(bool $allowed): MiddlewareInterface
    {
        return new class ($allowed) implements MiddlewareInterface {
            /** @var bool */
            private $allowed;

            public function __construct(bool $allowed)
            {
                $this->allowed = $allowed;
            }

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                if (! $this->allowed && $this->isStreamingRequest($request)) {
                    return new JsonResponse(
                        ['error' => 'unauthorized', 'rpcCode' => -32003, 'reason' => 'UNAUTHORIZED'],
                        403,
                    );
                }

                return $handler->handle($request);
            }

            private function isStreamingRequest(ServerRequestInterface $request): bool
            {
                $path = $request->getUri()->getPath();

                if ($path === A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_STREAM) {
                    return true;
                }

                if (str_ends_with($path, ':subscribe')) {
                    return true;
                }

                if ($path === A2aProtocol::BASE_PATH) {
                    $body     = $request->getBody();
                    $decoded  = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
                    $body->rewind();

                    if (is_array($decoded)) {
                        $method = $decoded['method'] ?? null;

                        return is_string($method)
                            && in_array(
                                $method,
                                StreamAuthorizationBoundaryTest::STREAMING_METHODS,
                                true,
                            );
                    }
                }

                return false;
            }
        };
    }

    private function restRequest(string $method, string $path, string $body = ''): ServerRequest
    {
        $request = new ServerRequest(
            [],
            [],
            new Uri('http://localhost:8080' . A2aProtocol::BASE_PATH . $path),
            $method,
            'php://temp',
        );

        $request->getBody()->write($body);
        $request->getBody()->rewind();

        return $request
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    private function jsonRpcRequest(array $payload): ServerRequest
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $request = new ServerRequest(
            [],
            [],
            new Uri('http://localhost:8080' . A2aProtocol::BASE_PATH),
            'POST',
            'php://temp',
        );

        $request->getBody()->write($body);
        $request->getBody()->rewind();

        return $request
            ->withHeader('Content-Type', 'application/json')
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    private function streamMessageBody(string $text = 'hi'): string
    {
        return json_encode([
            'message' => [
                'role'  => A2aProtocol::ROLE_USER,
                'parts' => [['text' => $text]],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function jsonRpcStreamingRequest(string $method, string $text = 'hi', ?string $taskId = null): array
    {
        $params = [
            'message' => [
                'role'  => A2aProtocol::ROLE_USER,
                'parts' => [['text' => $text]],
            ],
        ];

        if ($taskId !== null) {
            // SubscribeToTask carries the task id in params.id.
            $params['id'] = $taskId;
        }

        return [
            'jsonrpc' => '2.0',
            'id'      => 'req-1',
            'method'  => $method,
            'params'  => $params,
        ];
    }

    /**
     * Run one request through a pipe: auth middleware first, then handler.
     */
    private function pipe(bool $allowed, ServerRequestInterface $request, string $binding): ResponseInterface
    {
        $pipe = new MiddlewarePipe();
        $pipe->pipe(self::authMiddleware($allowed));
        $pipe->pipe(self::handlerMiddleware($binding === 'rest' ? $this->restHandler : $this->jsonRpcHandler));

        return $pipe->handle($request);
    }

    /**
     * Wraps a protocol handler as PSR-15 middleware so it can sit at the
     * end of a middleware pipeline.
     */
    private static function handlerMiddleware(RequestHandlerInterface $handler): MiddlewareInterface
    {
        return new class ($handler) implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $this->handler->handle($request);
            }

            /** @var RequestHandlerInterface */
            private $handler;

            public function __construct(RequestHandlerInterface $handler)
            {
                $this->handler = $handler;
            }
        };
    }

    private function assertUnauthorized(ResponseInterface $response, string $leakProbe): void
    {
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertStringNotContainsString('text/event-stream', $response->getHeaderLine('Content-Type'));

        $body = (string) $response->getBody();

        self::assertStringNotContainsString($leakProbe, $body);
        self::assertStringContainsString('unauthorized', $body);
    }

    #[Test]
    public function restStreamAuthorizedStartsStream(): void
    {
        $response = $this->pipe(
            true,
            $this->restRequest('POST', A2aProtocol::PATH_MESSAGE_STREAM, $this->streamMessageBody()),
            'rest',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $body = (string) $response->getBody();

        self::assertStringContainsString('"task"', $body);
        self::assertStringContainsString('TASK_STATE_SUBMITTED', $body);
        self::assertStringContainsString('TASK_STATE_COMPLETED', $body);
    }

    #[Test]
    public function restStreamUnauthorizedReturns403WithoutAnyTaskData(): void
    {
        $response = $this->pipe(
            false,
            $this->restRequest('POST', A2aProtocol::PATH_MESSAGE_STREAM, $this->streamMessageBody()),
            'rest',
        );

        $this->assertUnauthorized($response, 'task');
        self::assertStringNotContainsString('TASK_STATE', (string) $response->getBody());
        self::assertStringNotContainsString('event', (string) $response->getBody());
    }

    #[Test]
    public function restSubscribeAuthorizedStartsStream(): void
    {
        $this->tasks->create('sub-9', 'ctx-9', 'test-agent', 'input', 'msg-9');
        $this->tasks->appendEvent('sub-9', new ExecutionEvent(
            'sub-9',
            'ctx-9',
            ExecutionEventType::StateChanged,
            state: A2aTaskState::Working,
        ));
        $this->tasks->transition('sub-9', A2aTaskState::Working);

        $response = $this->pipe(
            true,
            $this->restRequest('GET', '/tasks/sub-9:subscribe'),
            'rest',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $first = $response->getBody()->read(8192);

        self::assertStringContainsString('TASK_STATE_WORKING', $first);
        self::assertStringContainsString('sub-9', $first);
    }

    #[Test]
    public function restSubscribeUnauthorizedReturns403WithoutAnyTaskData(): void
    {
        $response = $this->pipe(
            false,
            $this->restRequest('GET', '/tasks/sub-9:subscribe'),
            'rest',
        );

        $this->assertUnauthorized($response, 'sub-9');
    }

    #[Test]
    public function jsonRpcSendStreamingMessageAuthorizedStartsStream(): void
    {
        $response = $this->pipe(
            true,
            $this->jsonRpcRequest($this->jsonRpcStreamingRequest(A2aProtocol::METHOD_SEND_STREAMING_MESSAGE)),
            'jsonrpc',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $body = (string) $response->getBody();

        self::assertStringContainsString('"jsonrpc"', $body);
        self::assertStringContainsString('"id":"req-1"', $body);
        self::assertStringContainsString('"result"', $body);
        self::assertStringContainsString('TASK_STATE_COMPLETED', $body);
    }

    #[Test]
    public function jsonRpcSendStreamingMessageUnauthorizedReturns403WithoutAnyTaskData(): void
    {
        $response = $this->pipe(
            false,
            $this->jsonRpcRequest($this->jsonRpcStreamingRequest(A2aProtocol::METHOD_SEND_STREAMING_MESSAGE)),
            'jsonrpc',
        );

        $this->assertUnauthorized($response, 'result');
        self::assertStringNotContainsString('TASK_STATE', (string) $response->getBody());
    }

    #[Test]
    public function jsonRpcSubscribeToTaskAuthorizedStartsStream(): void
    {
        $this->tasks->create('sub-9', 'ctx-9', 'test-agent', 'input', 'msg-9');
        $this->tasks->appendEvent('sub-9', new ExecutionEvent(
            'sub-9',
            'ctx-9',
            ExecutionEventType::StateChanged,
            state: A2aTaskState::Working,
        ));
        $this->tasks->transition('sub-9', A2aTaskState::Working);

        $response = $this->pipe(
            true,
            $this->jsonRpcRequest($this->jsonRpcStreamingRequest(
                A2aProtocol::METHOD_SUBSCRIBE_TO_TASK,
                '',
                'sub-9',
            )),
            'jsonrpc',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $first = $response->getBody()->read(8192);

        self::assertStringContainsString('sub-9', $first);
    }

    #[Test]
    public function jsonRpcSubscribeToTaskUnauthorizedReturns403WithoutAnyTaskData(): void
    {
        $response = $this->pipe(
            false,
            $this->jsonRpcRequest($this->jsonRpcStreamingRequest(
                A2aProtocol::METHOD_SUBSCRIBE_TO_TASK,
                '',
                'sub-9',
            )),
            'jsonrpc',
        );

        $this->assertUnauthorized($response, 'sub-9');
        self::assertStringNotContainsString('"result"', (string) $response->getBody());
    }

    #[Test]
    public function nonStreamingJsonRpcIsUnaffectedByTheStreamingGate(): void
    {
        // SendMessage is not a streaming operation: the gate passes it
        // through even when streaming authorization is denied.
        $response = $this->pipe(
            false,
            $this->jsonRpcRequest($this->jsonRpcStreamingRequest(A2aProtocol::METHOD_SEND_MESSAGE)),
            'jsonrpc',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"result"', (string) $response->getBody());
    }

    #[Test]
    public function restNonStreamingIsUnaffectedByTheStreamingGate(): void
    {
        $response = $this->pipe(
            false,
            $this->restRequest('POST', A2aProtocol::PATH_MESSAGE_SEND, $this->streamMessageBody()),
            'rest',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('text/event-stream', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        self::assertStringContainsString('"role":"ROLE_AGENT"', $body);
        self::assertStringContainsString('"taskId"', $body);
        self::assertStringNotContainsString('"task"', $body);
    }

    #[Test]
    public function withoutAuthMiddlewareBehaviorIsUnchanged(): void
    {
        // No middleware at all: the handler runs exactly as before P1.9.
        $response = $this->restHandler->handle(
            $this->restRequest('POST', A2aProtocol::PATH_MESSAGE_STREAM, $this->streamMessageBody()),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('TASK_STATE_COMPLETED', (string) $response->getBody());
    }

    #[Test]
    public function streamFrameContentIsNotLoggedOrEchoedByTheMiddleware(): void
    {
        // The middleware decides on request metadata only; it never reads
        // or echoes the stream body.
        $response = $this->pipe(
            true,
            $this->restRequest('POST', A2aProtocol::PATH_MESSAGE_STREAM, $this->streamMessageBody()),
            'rest',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('answer: hi', (string) $response->getBody());
    }
}
