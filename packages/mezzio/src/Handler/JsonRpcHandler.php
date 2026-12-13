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
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function strtoupper;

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
    public function __construct(
        private TaskExecutionService $service,
        private TaskStoreInterface $tasks,
        private A2aObjectFactory $objects,
        private VersionNegotiator $versions,
        private ErrorResponseFactory $errors,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private StreamFrameTranslator $frameTranslator = new StreamFrameTranslator(),
    ) {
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
            $this->versions->assertSupported($request);

            return $this->dispatch($payload, $id);
        } catch (A2aError $e) {
            return $this->error($e, $id);
        } catch (Throwable $e) {
            return $this->error(A2aError::internalError($e->getMessage()), $id);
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

        /** @var mixed $rawParams */
        $rawParams = $payload['params'] ?? [];
        $params    = is_array($rawParams) ? $rawParams : [];

        return match ($method) {
            A2aProtocol::METHOD_SEND_MESSAGE    => $this->sendMessage($params, $id),
            A2aProtocol::METHOD_SEND_STREAMING_MESSAGE => $this->sendStreamingMessage($params, $id),
            A2aProtocol::METHOD_GET_TASK        => $this->getTask($params, $id),
            A2aProtocol::METHOD_LIST_TASKS      => $this->listTasks($id),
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

        return $this->result(['task' => $this->objects->taskFromExecutionResult($result)], $id);
    }

    /**
     * Collects the full event sequence for a streaming request.
     *
     * Phase 2 has no response hijack, so the frames are returned in a single
     * JSON-RPC result rather than written incrementally over SSE. The frame
     * order and content are identical to the REST binding.
     *
     * @param array<array-key, mixed> $params
     */
    private function sendStreamingMessage(array $params, string|int|null $id): ResponseInterface
    {
        $request = $this->buildRequest($params, $this->messageId($params));
        $sink    = $this->frameCollector(
            [['task' => $this->objects->initialTask((string) $request->taskId, $request->message->contextId)]],
            (string) $request->taskId,
        );

        $this->service->run($request, $sink);

        return $this->result(['stream' => $sink->frames], $id);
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

        return $this->result(['task' => $this->objects->taskFromRecord($record)], $id);
    }

    private function listTasks(string|int|null $id): ResponseInterface
    {
        $tasks = [];
        foreach ($this->tasks->all() as $record) {
            $tasks[] = $this->objects->taskFromRecord($record);
        }

        return $this->result([
            'tasks'         => $tasks,
            'totalSize'     => count($tasks),
            'pageSize'      => count($tasks),
            'nextPageToken' => '',
        ], $id);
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

        return $this->result(['task' => $this->objects->taskFromRecord($record)], $id);
    }

    private function extendedCard(string|int|null $id): ResponseInterface
    {
        throw A2aError::extendedAgentCardNotConfigured();
    }

    /**
     * Collects native execution events as legacy stream frames (E2 §3 handler
     * repoint): frame shapes match the pre-E2 EventTranslator output.
     *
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
        $contextId    = is_string($rawContextId) && $rawContextId !== ''
            ? $rawContextId
            : A2aMessage::newId();

        return new ExecutionRequest(
            A2aMessage::text($text, $contextId, $messageId),
            taskId: $this->resolveTaskId($message, $contextId),
        );
    }

    /**
     * Task ids are server-generated (spec 3.1.1).
     *
     * A client-supplied taskId is only a reference to work that already
     * exists: continuing an InputRequired task, say. If it does not resolve,
     * this is a new task and the server assigns the id. That is deliberately
     * more permissive than rejecting the request, because the alternative
     * breaks clients that send an id for correlation and expect the server to
     * own it anyway.
     *
     * @param array<array-key, mixed> $message
     */
    private function resolveTaskId(array $message, string $contextId): string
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
