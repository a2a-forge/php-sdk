<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Handler;

use A2aForge\Core\A2aError;
use A2aForge\Core\Message;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\TaskState;
use A2aForge\Core\TaskListQuery;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\TaskContextValidator;
use A2aForge\Mezzio\TaskListResponder;
use A2aForge\Mezzio\VersionNegotiator;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Stream\TaskEventStreamFactory;
use A2aForge\Mezzio\Stream\TaskStreamingService;
use A2aForge\Mezzio\StreamingTaskDriverInterface;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Core\TaskEventCursorReaderInterface;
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

use function explode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function substr;
use function trim;

use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * HTTP+JSON/REST binding for the A2A protocol (spec section 11).
 *
 * Routes: POST /a2a/message:send, POST /a2a/message:stream,
 * POST /a2a/tasks/{id}:subscribe, GET /a2a/tasks/{id}, GET /a2a/tasks,
 * POST /a2a/tasks/{id}:cancel. The four pushNotificationConfigs paths are
 * routed and rejected with PushNotificationNotSupportedError.
 */
final readonly class RestHandler implements RequestHandlerInterface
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
        private string $basePath = A2aProtocol::BASE_PATH,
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
        try {
            $this->versions->assertSupported($request);

            if (strtoupper($request->getMethod()) === 'POST') {
                $this->assertJsonContentType($request);
            }

            return $this->route($request);
        } catch (A2aError $e) {
            return $this->error($e);
        } catch (Throwable $e) {
            return $this->error(A2aError::internalError($e->getMessage()));
        }
    }

    private function route(ServerRequestInterface $request): ResponseInterface
    {
        $path   = $this->path($request);
        $method = $request->getMethod();

        // Push-notification operations are unsupported by this agent (the
        // agent card advertises pushNotifications=false). Per spec 3.4 they
        // MUST return PushNotificationNotSupportedError (-32003 / HTTP 400)
        // rather than a generic invalid-request or 405. Matches both the
        // /pushNotificationConfigs and /pushNotifications paths.
        if (str_contains($path, 'pushNotification')) {
            throw A2aError::pushNotificationNotSupported();
        }

        if ($path === A2aProtocol::PATH_MESSAGE_SEND && $method === 'POST') {
            return $this->sendMessage($this->body($request));
        }

        if ($path === A2aProtocol::PATH_MESSAGE_STREAM && $method === 'POST') {
            return $this->streamMessage($this->body($request));
        }

        if ($path === A2aProtocol::PATH_TASKS && $method === 'GET') {
            return $this->listTasks($request);
        }

        if ($path === A2aProtocol::PATH_TASKS && $method === 'POST') {
            throw A2aError::unsupportedOperation('Push Notification is not supported.');
        }

        $taskId = $this->taskIdFromPath($path);

        // Suffix routes are matched before the plain GET /tasks/{id} so a GET
        // on /tasks/{id}:subscribe or /tasks/{id}:cancel is rejected with 405
        // instead of being absorbed by the generic task getter.
        // SubscribeToTask and CancelTask are POST-only over HTTP+JSON
        // (spec 3.1.6 / 3.1.5); GET is not a defined binding.
        if ($taskId !== null && str_contains($path, ':subscribe')) {
            if ($method !== 'POST') {
                throw A2aError::unsupportedOperation('SubscribeToTask requires POST /tasks/{id}:subscribe.');
            }

            return $this->subscribeTask($taskId);
        }

        if ($taskId !== null && str_contains($path, ':cancel')) {
            if ($method !== 'POST') {
                throw A2aError::unsupportedOperation('CancelTask requires POST /tasks/{id}:cancel.');
            }

            return $this->cancelTask($taskId);
        }

        if ($taskId !== null && $method === 'GET') {
            return $this->getTask($taskId);
        }

        if ($path === A2aProtocol::PATH_EXTENDED_AGENT_CARD && $method === 'GET') {
            throw A2aError::unsupportedOperation('Extended agent card is not supported.');
        }

        throw A2aError::invalidRequest(sprintf('No A2A operation for %s %s', $method, $path));
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function sendMessage(array $body): ResponseInterface
    {
        // returnImmediately (spec 3.1.1) decides whether this request blocks.
        if ($this->returnImmediately($body)) {
            $record = $this->service->submit($this->buildRequest($body));

            return $this->json(['task' => $this->objects->taskFromRecord($record)]);
        }

        $result = $this->service->run($this->buildRequest($body));

        // Spec 4.1.6: message:send returns a Message when the operation
        // completes immediately with an agent response; returns a Task
        // for async or non-terminal outcomes (e.g. Failed, InputRequired).
        if ($result->state === TaskState::Completed) {
            $message = $this->objects->messageFromExecutionResult($result, $result->taskId);

            if ($message !== null) {
                return $this->json(['message' => $message]);
            }
        }

        return $this->json(['task' => $this->objects->taskFromExecutionResult($result)]);
    }

    /**
     * The stream opens with the Task object and then carries status and
     * artifact updates until the task reaches a terminal state (spec 3.1.2).
     *
     * @param array<array-key, mixed> $body
     */
    private function streamMessage(array $body): ResponseInterface
    {
        $request = $this->buildRequest($body);
        $stream  = $this->streaming->startForSend(
            $request,
            null,
            TaskEventStreamFactory::sseChunk(...),
        );

        return $this->sseResponse($stream);
    }

    private function subscribeTask(string $taskId): ResponseInterface
    {
        if ($taskId === '') {
            throw A2aError::invalidParams('Task id is required for SubscribeToTask.');
        }

        // Spec 3.1.6 / 3.4.2 (STREAM-SUB-004, CORE-MULTI-004): subscribing to
        // a non-existent task MUST return TaskNotFound (404 / -32001), not a
        // stream or a generic 400.
        if (!$this->tasks->has($taskId)) {
            throw A2aError::taskNotFound($taskId);
        }

        $stream = $this->streaming->startForSubscribe($taskId, TaskEventStreamFactory::sseChunk(...));

        return $this->sseResponse($stream);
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

    private function getTask(string $taskId): ResponseInterface
    {
        $record = $this->tasks->get($taskId);

        return $this->json(['task' => $this->objects->taskFromRecord($record)]);
    }

    /**
     * Spec 3.1.5: the agent attempts cancellation. An unclaimed task is
     * canceled outright; a running one is flagged and its worker stops at the
     * next checkpoint. A terminal task is rejected with
     * TaskNotCancelableError, and an unknown id is a 404.
     */
    private function cancelTask(string $taskId): ResponseInterface
    {
        // Spec 3.4.2: a nonexistent task id MUST yield TaskNotFound (404),
        // not TaskNotCancelable (400).
        if (!$this->tasks->has($taskId)) {
            throw A2aError::taskNotFound($taskId);
        }

        $record = $this->service->requestCancel($taskId);

        return $this->json($this->objects->taskFromRecord($record));
    }

    private function assertJsonContentType(ServerRequestInterface $request): void
    {
        $contentType = $request->getHeaderLine('Content-Type');
        if ($contentType === '') {
            return;
        }

        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($mediaType !== 'application/json' && $mediaType !== 'application/a2a+json') {
            throw A2aError::contentTypeNotSupported(
                sprintf('Content-Type "%s" is not supported; expected application/json or application/a2a+json.', $contentType),
            );
        }
    }

    private function listTasks(ServerRequestInterface $request): ResponseInterface
    {
        $query = TaskListQuery::fromParams($request->getQueryParams());

        return $this->json(TaskListResponder::respond($this->tasks, $this->objects, $query));
    }

    /**
     * @param array<array-key, mixed> $body
     * @throws A2aError
     */
    private function buildRequest(array $body): ExecutionRequest
    {
        $message = $body['message'] ?? null;

        if (! is_array($message)) {
            throw A2aError::invalidParams('"message" is required.');
        }

        $role = $message['role'] ?? null;
        if (! is_string($role) || strtoupper($role) !== A2aProtocol::ROLE_USER) {
            throw A2aError::invalidParams('"message.role" must be ROLE_USER.');
        }

        $text = $this->objects->textFromMessage($message);

        /** @var mixed $rawContextId */
        $rawContextId = $message['contextId'] ?? $body['contextId'] ?? null;

        // CORE-MULTI-005: when a request references an existing task but omits
        // contextId, infer it from the stored task record instead of generating
        // a new one.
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

        $resolvedTaskId = $this->resolveTaskId($message);

        TaskContextValidator::assertMatches($this->tasks, $resolvedTaskId, is_string($rawContextId) ? $rawContextId : null);

        return new ExecutionRequest(
            $protocolMessage,
            taskId: $resolvedTaskId,
        );
    }

    /**
     * Task ids are server-generated (spec 3.1.1). A client-supplied taskId is
     * only a reference to work that already exists; if it does not resolve,
     * this is a new task and the server assigns the id.
     *
     * @param array<array-key, mixed> $message
     */
    private function resolveTaskId(array $message): string
    {
        /** @var mixed $rawTaskId */
        $rawTaskId = $message['taskId'] ?? null;

        if (is_string($rawTaskId) && $rawTaskId !== '') {
            if ($this->tasks->has($rawTaskId)) {
                return $rawTaskId;
            }

            // Spec 3.4.2 (CORE-MULTI-004): a client-supplied taskId that does
            // not correspond to an existing task MUST yield TaskNotFound
            // (404 / -32001), not a silently created new task.
            throw A2aError::taskNotFound($rawTaskId);
        }

        return Message::newId();
    }

    /**
     * Read `configuration.returnImmediately` (spec 3.1.1). Absent or not a
     * boolean means false: block until the task reaches a terminal or
     * interrupted state.
     *
     * @param array<array-key, mixed> $body
     */
    private function returnImmediately(array $body): bool
    {
        $configuration = $body['configuration'] ?? null;

        if (! is_array($configuration)) {
            return false;
        }

        return ($configuration['returnImmediately'] ?? null) === true;
    }

    /**
     * The Message.messageId, used as the submit idempotency key.
     *
     * @param array<array-key, mixed> $body
     */
    private function messageId(array $body): ?string
    {
        $message = $body['message'] ?? null;

        if (! is_array($message)) {
            return null;
        }

        /** @var mixed $rawMessageId */
        $rawMessageId = $message['messageId'] ?? null;

        return is_string($rawMessageId) && $rawMessageId !== '' ? $rawMessageId : null;
    }

    private function path(ServerRequestInterface $request): string
    {
        $path = $request->getUri()->getPath();
        $base = $this->basePath;

        if (str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        return $path === '' ? '/' : $path;
    }

    private function taskIdFromPath(string $path): ?string
    {
        if (! str_starts_with($path, A2aProtocol::PATH_TASKS . '/')) {
            return null;
        }

        $remainder = substr($path, strlen(A2aProtocol::PATH_TASKS) + 1);

        if ($remainder === '') {
            return null;
        }

        return explode(':', $remainder)[0];
    }

    /**
     * @return array<array-key, mixed>
     * @throws A2aError
     */
    private function body(ServerRequestInterface $request): array
    {
        $raw = (string) $request->getBody();

        if (trim($raw) === '') {
            throw A2aError::jsonParse('Request body is empty.');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw A2aError::jsonParse('Invalid JSON payload: ' . $e->getMessage());
        }

        if (! is_array($decoded)) {
            throw A2aError::invalidRequest('Request body must be a JSON object.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload): ResponseInterface
    {
        return $this->jsonResponse($payload)
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    private function error(A2aError $error): ResponseInterface
    {
        return $this->jsonResponse($this->errors->toStatusBody($error), $error->httpStatus)
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    /**
     * PSR-17 JSON response (E2 §7) with Diactoros JsonResponse-compatible
     * encoding flags so wire bytes are unchanged.
     *
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        $body = json_encode(
            $payload,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return $this->responses->createResponse($status)
            ->withBody($this->streams->createStream($body));
    }
}
