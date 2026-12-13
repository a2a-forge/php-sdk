<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Handler;

use A2aForge\Core\A2aError;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aProtocol;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\VersionNegotiator;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Mezzio\ErrorResponseFactory;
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

use function count;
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
 * GET /a2a/tasks/{id}, GET /a2a/tasks, POST /a2a/tasks/{id}:cancel.
 */
final readonly class RestHandler implements RequestHandlerInterface
{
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
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->versions->assertSupported($request);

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

        if ($path === A2aProtocol::PATH_MESSAGE_SEND && $method === 'POST') {
            return $this->sendMessage($this->body($request));
        }

        if ($path === A2aProtocol::PATH_MESSAGE_STREAM && $method === 'POST') {
            return $this->streamMessage($this->body($request));
        }

        if ($path === A2aProtocol::PATH_TASKS && $method === 'GET') {
            return $this->listTasks();
        }

        if ($path === A2aProtocol::PATH_TASKS && $method === 'POST') {
            throw A2aError::unsupportedOperation('Push Notification is not supported.');
        }

        $taskId = $this->taskIdFromPath($path);

        if ($taskId !== null && $method === 'GET') {
            return $this->getTask($taskId);
        }

        if ($taskId !== null && str_contains($path, ':cancel')) {
            return $this->cancelTask($taskId);
        }

        if ($path === A2aProtocol::PATH_EXTENDED_AGENT_CARD && $method === 'GET') {
            throw A2aError::extendedAgentCardNotConfigured();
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

            return $this->json($this->objects->taskFromRecord($record));
        }

        $result = $this->service->run($this->buildRequest($body));

        return $this->json($this->objects->taskFromExecutionResult($result));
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
        $sink    = $this->frameCollector(
            [['task' => $this->objects->initialTask((string) $request->taskId, $request->message->contextId)]],
            (string) $request->taskId,
        );

        $this->service->run($request, $sink);

        $sse = '';
        foreach ($sink->frames as $frame) {
            $sse .= $this->frame($frame);
        }

        return $this->responses->createResponse(200)
            ->withBody($this->streams->createStream($sse))
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('Connection', 'keep-alive')
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    private function getTask(string $taskId): ResponseInterface
    {
        $record = $this->tasks->get($taskId);

        return $this->json($this->objects->taskFromRecord($record));
    }

    /**
     * Spec 3.1.5: the agent attempts cancellation. An unclaimed task is
     * canceled outright; a running one is flagged and its worker stops at the
     * next checkpoint. A terminal task is rejected with
     * TaskNotCancelableError, and an unknown id is a 404.
     */
    private function cancelTask(string $taskId): ResponseInterface
    {
        $record = $this->service->requestCancel($taskId);

        return $this->json($this->objects->taskFromRecord($record));
    }

    private function listTasks(): ResponseInterface
    {
        $tasks = [];
        foreach ($this->tasks->all() as $record) {
            $tasks[] = $this->objects->taskFromRecord($record);
        }

        return $this->json([
            'tasks'         => $tasks,
            'totalSize'     => count($tasks),
            'pageSize'      => count($tasks),
            'nextPageToken' => '',
        ]);
    }

    /**
     * @param list<array<string, mixed>> $initialFrames
     * @return ExecutionEventSink&object{frames: list<array<string, mixed>>}
     */
    private function frameCollector(array $initialFrames, string $taskId): ExecutionEventSink
    {
        $tasks   = $this->tasks;
        $objects = $this->objects;

        return new class (
            $initialFrames,
            $objects,
            $tasks,
            $taskId,
            $this->frameTranslator,
        ) implements ExecutionEventSink {
            /** @var list<array<string, mixed>> */
            public array $frames;

            /**
             * @param list<array<string, mixed>> $initialFrames
             */
            public function __construct(
                array $initialFrames,
                private readonly A2aObjectFactory $objects,
                private readonly TaskStoreInterface $tasks,
                private readonly string $id,
                private readonly StreamFrameTranslator $frameTranslator,
            ) {
                $this->frames = $initialFrames;
            }

            #[Override]
            public function onEvent(ExecutionEvent $event): void
            {
                $frame = $this->frameTranslator->toFrame($event, $this->objects);

                if ($frame !== null) {
                    $this->frames[] = $frame;
                }
            }

            #[Override]
            public function isCancelRequested(): bool
            {
                return $this->tasks->isCancelRequested($this->id);
            }
        };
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
        $contextId    = is_string($rawContextId) && $rawContextId !== ''
            ? $rawContextId
            : A2aMessage::newId();

        return new ExecutionRequest(
            A2aMessage::text($text, $contextId, $this->messageId($body)),
            taskId: $this->resolveTaskId($message),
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

        if (is_string($rawTaskId) && $rawTaskId !== '' && $this->tasks->has($rawTaskId)) {
            return $rawTaskId;
        }

        return A2aMessage::newId();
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
     * @param array<string, mixed> $frame
     */
    private function frame(array $frame): string
    {
        return 'data: ' . json_encode(
            $frame,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n\n";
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
