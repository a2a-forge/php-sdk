<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Handler;

use A2aForge\Core\A2aError;
use A2aForge\Core\Message;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\TaskState;
use A2aForge\Core\TaskListQuery;
use A2aForge\Core\TaskEventCursorReaderInterface;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\TaskContextValidator;
use A2aForge\Mezzio\TaskListResponder;
use A2aForge\Mezzio\VersionNegotiator;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Stream\TaskStreamingService;
use A2aForge\Mezzio\StreamingTaskDriverInterface;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskStoreInterface;
use Override;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use InvalidArgumentException;

use function count;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function strtolower;
use function strtoupper;
use function trim;

use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * JSON-RPC 2.0 binding for the A2A protocol (spec section 9).
 *
 * Implemented methods: SendMessage, SendStreamingMessage, GetTask,
 * ListTasks, CancelTask and GetExtendedAgentCard. Unsupported methods return
 * -32601 Method not found rather than a fabricated success.
 */
final readonly class JsonRpcHandler implements RequestHandlerInterface
{
    private readonly TaskStreamingService $streaming;

    public function __construct(
        private TaskExecutionService $service,
        private TaskStoreInterface $tasks,
        private A2aObjectFactory $objects,
        private VersionNegotiator $versions,
        private ErrorResponseFactory $errors,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private StreamFrameTranslator $frameTranslator = new StreamFrameTranslator(),
        ?TaskEventCursorReaderInterface $cursorReader = null,
        ?StreamingTaskDriverInterface $streamingDriver = null,
        int $streamPollIntervalMs = 100,
        int $streamPageSize = 100,
        int $streamMaxLifetimeSeconds = 0,
    ) {
        if ($streamPollIntervalMs <= 0) {
            throw new InvalidArgumentException('streamPollIntervalMs must be greater than zero.');
        }
        if ($streamPageSize <= 0) {
            throw new InvalidArgumentException('streamPageSize must be greater than zero.');
        }

        $this->streaming = new TaskStreamingService(
            $tasks,
            $cursorReader ?? ($tasks instanceof TaskEventCursorReaderInterface ? $tasks : null),
            $service,
            $objects,
            $streamingDriver,
            $streamPollIntervalMs,
            $streamPageSize,
            $streamMaxLifetimeSeconds,
            $frameTranslator,
        );
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = $this->decode($request);
        $id      = $this->requestId($payload);

        if (! is_array($payload)) {
            return $this->error(
                A2aError::jsonParse('Invalid JSON payload.'),
                $id,
            );
        }

        try {
            $this->assertJsonContentType($request);
            $this->versions->assertSupported($request);

            return $this->dispatch($payload, $id);
        } catch (A2aError $e) {
            return $this->error($e, $id);
        } catch (Throwable $e) {
            return $this->error(A2aError::internalError($e->getMessage()), $id);
        }
    }

    /**
     * JSON-RPC 2.0 requires application/json. A wrong media type is a
     * protocol error (-32005) rather than a silent parse attempt.
     */
    private function assertJsonContentType(ServerRequestInterface $request): void
    {
        $contentType = $request->getHeaderLine('Content-Type');

        if ($contentType === '') {
            return;
        }

        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        if ($mediaType !== A2aProtocol::JSONRPC_MEDIA_TYPE) {
            throw A2aError::contentTypeNotSupported(sprintf(
                'Unsupported Content-Type "%s"; expected "%s".',
                $contentType,
                A2aProtocol::JSONRPC_MEDIA_TYPE,
            ));
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function dispatch(
        array $payload,
        string|int|null $id,
    ): ResponseInterface {
        $method = $payload['method'] ?? null;

        if (! is_string($method) || $method === '') {
            throw A2aError::invalidRequest('Missing "method" in JSON-RPC request.');
        }

        if (($payload['jsonrpc'] ?? null) !== '2.0') {
            throw A2aError::invalidRequest('"jsonrpc" must be "2.0".');
        }

        // Push-notification operations are unsupported by this agent (the
        // agent card advertises pushNotifications=false). Per spec 3.4 they
        // MUST return PushNotificationNotSupportedError (-32003 / HTTP 400)
        // rather than a generic method-not-found.
        if (str_contains($method, 'PushNotification')) {
            throw A2aError::pushNotificationNotSupported();
        }

        /** @var mixed $rawParams */
        $rawParams = $payload['params'] ?? [];
        $params    = is_array($rawParams) ? $rawParams : [];

        return match ($method) {
            A2aProtocol::METHOD_SEND_MESSAGE    => $this->sendMessage($params, $id),
            A2aProtocol::METHOD_SEND_STREAMING_MESSAGE => $this->sendStreamingMessage($params, $id),
            A2aProtocol::METHOD_SUBSCRIBE_TO_TASK => $this->subscribeToTask($params, $id),
            A2aProtocol::METHOD_GET_TASK        => $this->getTask($params, $id),
            A2aProtocol::METHOD_LIST_TASKS      => $this->listTasks($params, $id),
            A2aProtocol::METHOD_CANCEL_TASK     => $this->cancelTask($params, $id),
            A2aProtocol::METHOD_GET_EXTENDED_AGENT_CARD => $this->extendedCard($id),
            default                              => throw A2aError::methodNotFound($method),
        };
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function sendMessage(array $params, string|int|null $id): ResponseInterface
    {
        $messageId = $this->messageId($params);

        // returnImmediately (spec 3.1.1) decides whether this request blocks.
        // The default is false: the caller asked for an answer, so we produce
        // one before responding.
        if ($this->returnImmediately($params)) {
            $record = $this->service->submit($this->buildRequest($params, $messageId));

            return $this->result(['task' => $this->objects->taskFromRecord($record)], $id);
        }

        $result = $this->service->run($this->buildRequest($params, $messageId));

        // Spec 4.1.6: message:send returns a Message when the operation
        // completes immediately with an agent response; returns a Task
        // for async or non-terminal outcomes (e.g. Failed, InputRequired).
        if ($result->state === TaskState::Completed) {
            $message = $this->objects->messageFromExecutionResult($result, $result->taskId);

            if ($message !== null) {
                return $this->result(['message' => $message], $id);
            }
        }

        return $this->result(['task' => $this->objects->taskFromExecutionResult($result)], $id);
    }

    /**
     * Streaming is delivered incrementally over SSE: the handler
     * submits the task and returns a lazy body tailing the persisted
     * history; each `data:` payload is one JSON-RPC response whose
     * result is a single StreamResponse (never a buffered array).
     *
     * @param array<array-key, mixed> $params
     */
    private function sendStreamingMessage(array $params, string|int|null $id): ResponseInterface
    {
        $messageId = $this->messageId($params);
        $request   = $this->buildRequest($params, $messageId);
        $stream    = $this->streaming->startForSend(
            $request,
            $messageId,
            fn (array $frame): string => $this->jsonRpcFrame($frame, $id),
        );

        return $this->sseResponse($stream);
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function subscribeToTask(array $params, string|int|null $id): ResponseInterface
    {
        /** @var mixed $taskId */
        $taskId = $params['id'] ?? null;

        if (! is_string($taskId) || $taskId === '') {
            throw A2aError::invalidParams('"id" is required for SubscribeToTask.');
        }

        // Spec 3.1.6 / 3.4.2 (STREAM-SUB-004, CORE-MULTI-004): subscribing to
        // a non-existent task MUST return TaskNotFound (-32001), not a stream
        // or a generic 400. Check existence explicitly before attempting to
        // establish the subscription, matching the REST binding's behaviour
        // (RestHandler::subscribeTask()). The subsequent snapshotWithCursor()
        // call is the authoritative re-check against the store, so a task
        // deleted between this check and the snapshot read still surfaces as
        // TASK_NOT_FOUND (TOCTOU-safe).
        if (!$this->tasks->has($taskId)) {
            throw A2aError::taskNotFound($taskId);
        }

        $stream = $this->streaming->startForSubscribe(
            $taskId,
            fn (array $frame): string => $this->jsonRpcFrame($frame, $id),
        );

        return $this->sseResponse($stream);
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function jsonRpcFrame(array $frame, string|int|null $id): string
    {
        return "data: " . json_encode(
            ['jsonrpc' => '2.0', 'id' => $id, 'result' => $frame],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n\n";
    }

    private function sseResponse(\Psr\Http\Message\StreamInterface $stream): ResponseInterface
    {
        return $this->responses->createResponse(200)
            ->withBody($stream)
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('Connection', 'keep-alive')
            ->withHeader('X-Accel-Buffering', 'no')
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function getTask(array $params, string|int|null $id): ResponseInterface
    {
        /** @var mixed $taskId */
        $taskId = $params['id'] ?? null;

        if (! is_string($taskId) || $taskId === '') {
            throw A2aError::invalidParams('"id" is required for GetTask.');
        }

        $record = $this->tasks->get($taskId);

        return $this->result($this->objects->taskFromRecord($record), $id);
    }

    private function listTasks(array $params, string|int|null $id): ResponseInterface
    {
        $query = TaskListQuery::fromParams($params);

        return $this->result(TaskListResponder::respond($this->tasks, $this->objects, $query), $id);
    }

    /**
     * Spec 3.1.5: the agent attempts cancellation. A task that no worker has
     * claimed yet is canceled outright; a running one is flagged and the worker
     * stops at its next checkpoint, because an in-flight LLM call cannot be
     * interrupted. Either way the caller gets the current task back, and a
     * terminal task is rejected with TaskNotCancelableError.
     *
     * @param array<array-key, mixed> $params
     */
    private function cancelTask(array $params, string|int|null $id): ResponseInterface
    {
        /** @var mixed $taskId */
        $taskId = $params['id'] ?? null;

        if (! is_string($taskId) || $taskId === '') {
            throw A2aError::invalidParams('"id" is required for CancelTask.');
        }

        $record = $this->service->requestCancel($taskId);

        return $this->result($this->objects->taskFromRecord($record), $id);
    }

    private function extendedCard(string|int|null $id): ResponseInterface
    {
        // Spec 3.3.4 (CORE-CAP-003): when the agent card does not advertise
        // extendedAgentCard support, GetExtendedAgentCard MUST return
        // UnsupportedOperationError (-32004 / HTTP 405), not
        // ExtendedAgentCardNotConfiguredError (-32007), which is reserved for
        // the "declared supported but not configured" case (CARD-EXT-002).
        throw A2aError::unsupportedOperation('Extended agent card is not supported.');
    }

    /**
     * @param array<array-key, mixed> $params
     * @throws A2aError
     */
    private function buildRequest(array $params, ?string $messageId): ExecutionRequest
    {
        $message = $params['message'] ?? null;

        if (! is_array($message)) {
            throw A2aError::invalidParams('"message" is required for SendMessage.');
        }

        $role = $message['role'] ?? null;
        if (! is_string($role) || strtoupper($role) !== A2aProtocol::ROLE_USER) {
            throw A2aError::invalidParams('"message.role" must be ROLE_USER.');
        }

        $text = $this->objects->textFromMessage($message);

        /** @var mixed $rawContextId */
        $rawContextId = $message['contextId'] ?? $params['contextId'] ?? null;

        // CORE-MULTI-005: when a request references an existing task but omits
        // contextId, infer it from the stored task record instead of generating
        // a new one. The downstream pipeline (executeFresh) already restores
        // the stored contextId for execution, but the protocol Message must carry
        // the correct value from construction.
        $inferredContextId = null;
        if (! is_string($rawContextId) || $rawContextId === '') {
            /** @var mixed $rawTaskId */
            $rawTaskId = $message['taskId'] ?? null;
            if (is_string($rawTaskId) && $rawTaskId !== '' && $this->tasks->has($rawTaskId)) {
                $inferredContextId = $this->tasks->get($rawTaskId)->contextId;
            }
        }

        $contextId = is_string($rawContextId) && $rawContextId !== ''
            ? $rawContextId
            : ($inferredContextId ?? Message::newId());

        $protocolMessage = \A2aForge\Core\MessageJsonCodec::decode($message);
        if ($protocolMessage->contextId === null) {
            $protocolMessage = new \A2aForge\Core\Message(
                messageId: $protocolMessage->messageId,
                role: $protocolMessage->role,
                parts: $protocolMessage->parts,
                contextId: $contextId,
                taskId: $protocolMessage->taskId,
                metadata: $protocolMessage->metadata,
                extensions: $protocolMessage->extensions,
                referenceTaskIds: $protocolMessage->referenceTaskIds,
            );
        }

        $resolvedTaskId = $this->resolveTaskId($message, $contextId);

        TaskContextValidator::assertMatches($this->tasks, $resolvedTaskId, is_string($rawContextId) ? $rawContextId : null);

        return new ExecutionRequest(
            $protocolMessage,
            taskId: $resolvedTaskId,
        );
    }

    /**
     * Task ids are server-generated (spec 3.1.1).
     *
     * A client-supplied taskId is only a reference to work that already
     * exists: continuing an InputRequired task, say. Per spec 3.4.2
     * (CORE-MULTI-004), if a client supplies a taskId that does not
     * correspond to an existing task, the agent MUST return
     * TaskNotFoundError (-32001 / HTTP 404) — it must NOT silently create a
     * new task under that id. Only when no taskId is supplied does the
     * server generate a new one.
     *
     * @param array<array-key, mixed> $message
     */
    private function resolveTaskId(array $message, string $contextId): string
    {
        /** @var mixed $rawTaskId */
        $rawTaskId = $message['taskId'] ?? null;

        if (is_string($rawTaskId) && $rawTaskId !== '') {
            if ($this->tasks->has($rawTaskId)) {
                return $rawTaskId;
            }

            throw A2aError::taskNotFound($rawTaskId);
        }

        return Message::newId();
    }

    /**
     * Read `configuration.returnImmediately` (spec 3.1.1). Absent or not a
     * boolean means false: block until the task reaches a terminal or
     * interrupted state, which is the behaviour of every pre-1.0 client.
     *
     * @param array<array-key, mixed> $params
     */
    private function returnImmediately(array $params): bool
    {
        $configuration = $params['configuration'] ?? null;

        if (! is_array($configuration)) {
            return false;
        }

        return ($configuration['returnImmediately'] ?? null) === true;
    }

    /**
     * The Message.messageId, used as the submit idempotency key.
     *
     * @param array<array-key, mixed> $params
     */
    private function messageId(array $params): ?string
    {
        $message = $params['message'] ?? null;

        if (! is_array($message)) {
            return null;
        }

        /** @var mixed $rawMessageId */
        $rawMessageId = $message['messageId'] ?? null;

        return is_string($rawMessageId) && $rawMessageId !== '' ? $rawMessageId : null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decode(ServerRequestInterface $request): ?array
    {
        $body = (string) $request->getBody();

        if ($body === '') {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<array-key, mixed>|null $payload
     */
    private function requestId(?array $payload): string|int|null
    {
        /** @var mixed $id */
        $id = $payload['id'] ?? null;

        return is_string($id) || is_int($id) ? $id : null;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function result(array $result, string|int|null $id = null): ResponseInterface
    {
        return $this->jsonResponse([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => $result,
        ])
            ->withHeader('Content-Type', A2aProtocol::JSONRPC_MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    private function error(A2aError $error, string|int|null $id): ResponseInterface
    {
        return $this->jsonResponse($this->errors->toJsonRpcError($error, $id))
            ->withHeader('Content-Type', A2aProtocol::JSONRPC_MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    /**
     * PSR-17 JSON response (E2 §7) with Diactoros JsonResponse-compatible
     * encoding flags so wire bytes are unchanged.
     *
     * @param array<string, mixed> $data
     */
    private function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        $body = json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return $this->responses->createResponse($status)
            ->withBody($this->streams->createStream($body));
    }
}
