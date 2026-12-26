<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Client\Http\BoundedHttpClientInterface;
use A2aForge\Client\Http\ResponseSizeExceededException;
use A2aForge\Core\A2aClientInterface;
use A2aForge\Core\A2aError;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\Message;
use A2aForge\Core\MessageJsonCodec;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use InvalidArgumentException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_values;
use function is_array;
use function is_finite;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function min;
use function preg_match;
use function sprintf;
use function strtoupper;
use function substr;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Native A2A protocol client (JSON-RPC binding) implementing CORE's
 * {@see A2aClientInterface} over an injected PSR-18 transport.
 *
 * Timeout honesty (E6.5 decision doc §5, E6.0.1 WS3): when the transport
 * implements {@see BoundedHttpClientInterface} every request is sent with
 * an explicit per-request timeout (`transportTimeoutSeconds`, capped by
 * any remaining operation budget); with a plain PSR-18 transport no
 * timeout is claimed. A blocking budget decomposes into submit + poll so
 * the server-issued task handle is always known; budget expiry returns
 * the last observed non-terminal state with `a2a.still_running` metadata —
 * never a fabricated failure of remote work. A transport timeout on a
 * handle-less blocking send is a transport failure result, because no
 * server-issued handle exists to report.
 *
 * Remote outcomes never throw: JSON-RPC errors, HTTP errors, transport
 * failures and malformed payloads all become `Failed` results carrying
 * categorized metadata (`a2a.transport_error`, `a2a.remote_error_code`,
 * `a2a.remote_error_reason`, `a2a.http_status`). Only programmer errors
 * (invalid budget/wait arguments) throw `InvalidArgumentException`.
 * Unknown remote task states follow the F-A9 lossless mapping:
 * `Failed` + `a2a.state_unmapped` + bounded `a2a.remote_state_raw`.
 *
 * No retries, no transport construction, no environment reads; the
 * request's opaque `ExecutionRequest.metadata` stays local to the caller
 * and is not put on the wire.
 */
final class JsonRpcA2aClient implements A2aClientInterface
{
    public const META_TRANSPORT_ERROR = 'a2a.transport_error';
    public const META_HTTP_STATUS     = 'a2a.http_status';
    public const META_REMOTE_ERROR_CODE   = 'a2a.remote_error_code';
    public const META_REMOTE_ERROR_REASON = 'a2a.remote_error_reason';
    public const META_REMOTE_STATE_RAW    = 'a2a.remote_state_raw';
    public const META_STATE_UNMAPPED      = 'a2a.state_unmapped';
    public const META_STILL_RUNNING       = 'a2a.still_running';

    public const TRANSPORT_TIMEOUT          = 'timeout';
    public const TRANSPORT_CONNECTION       = 'connection';
    public const TRANSPORT_RESPONSE_TOO_LARGE = 'response_too_large';
    public const TRANSPORT_INVALID_RESPONSE   = 'invalid_response';
    public const TRANSPORT_HTTP_ERROR         = 'http_error';
    public const TRANSPORT_SINK_FAILURE       = 'sink_failure';

    private const RAW_STATE_MAX_CHARS = 256;

    private int $nextRequestId = 1;

    public function __construct(
        private readonly ClientConfig $config,
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    #[Override]
    public function sendMessage(ExecutionRequest $request, ?float $budgetSeconds = null): ExecutionResult
    {
        if ($budgetSeconds === null) {
            $outcome = $this->rpcCall(
                A2aProtocol::METHOD_SEND_MESSAGE,
                $this->sendMessageParams($request, null, false),
                $request->taskId ?? '',
                $request->message->contextId,
                null,
            );

            if ($outcome['transportCategory'] === self::TRANSPORT_TIMEOUT && ($request->taskId ?? '') !== '') {
                // Continuation of a known task: the handle is real, so the
                // honest answer is still-running, not a failure.
                return $this->stillRunningResult(
                    new ExecutionResult(
                        $request->taskId,
                        $request->message->contextId,
                        TaskState::Working,
                    ),
                    self::TRANSPORT_TIMEOUT,
                );
            }

            return $outcome['result'];
        }

        self::assertPositiveFinite($budgetSeconds, 'Blocking budget');

        $deadline = microtime(true) + $budgetSeconds;
        $submit   = $this->rpcCall(
            A2aProtocol::METHOD_SEND_MESSAGE,
            $this->sendMessageParams($request, null, true),
            $request->taskId ?? '',
            $request->message->contextId,
            $budgetSeconds,
        );

        if ($submit['transportCategory'] !== null || $submit['result']->isTerminal() || $submit['result']->taskId === '') {
            // No handle could be obtained (transport failure), the peer
            // already finished the task synchronously, or it returned no
            // task id to poll: report as-is.
            return $submit['result'];
        }

        return $this->pollUntilTerminalOrDeadline(
            $submit['result']->taskId,
            $submit['result']->contextId,
            $deadline,
            $this->config->pollIntervalMs,
            $submit['result'],
        );
    }

    #[Override]
    public function submitTask(ExecutionRequest $request, ?string $messageId = null): ExecutionResult
    {
        $outcome = $this->rpcCall(
            A2aProtocol::METHOD_SEND_MESSAGE,
            $this->sendMessageParams($request, $messageId, true),
            $request->taskId ?? '',
            $request->message->contextId,
            null,
        );

        return $outcome['result'];
    }

    #[Override]
    public function getTask(string $taskId, string $contextId): ExecutionResult
    {
        return $this->pollOnce($taskId, $contextId, null)['result'];
    }

    #[Override]
    public function cancelTask(string $taskId, string $contextId): ExecutionResult
    {
        $outcome = $this->rpcCall(
            A2aProtocol::METHOD_CANCEL_TASK,
            ['id' => $taskId],
            $taskId,
            $contextId,
            null,
        );

        return $outcome['result'];
    }

    #[Override]
    public function waitForTask(
        string $taskId,
        string $contextId,
        float $timeoutSeconds = 300.0,
        int $pollIntervalMs = 500,
    ): ExecutionResult {
        self::assertPositiveFinite($timeoutSeconds, 'Wait timeout');

        if ($pollIntervalMs < 1) {
            throw new InvalidArgumentException('Poll interval must be a positive number of milliseconds.');
        }

        $initial = new ExecutionResult($taskId, $contextId, TaskState::Submitted);

        return $this->pollUntilTerminalOrDeadline(
            $taskId,
            $contextId,
            microtime(true) + $timeoutSeconds,
            $pollIntervalMs,
            $initial,
        );
    }

    /**
     * Polls GetTask until a terminal result arrives or the deadline passes.
     * Transport failures never abort the wait — the deadline governs — and
     * are remembered so an expired wait can report the last category.
     */
    private function pollUntilTerminalOrDeadline(
        string $taskId,
        string $contextId,
        float $deadline,
        int $pollIntervalMs,
        ExecutionResult $initial,
    ): ExecutionResult {
        $last         = $initial;
        $lastCategory = null;

        if ($last->isTerminal()) {
            return $last;
        }

        while (true) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0.0) {
                break;
            }

            $outcome = $this->pollOnce($taskId, $contextId, $remaining);

            if ($outcome['transportCategory'] === null) {
                $last         = $outcome['result'];
                $lastCategory = null;

                if ($last->isTerminal()) {
                    return $last;
                }
            } else {
                $lastCategory = $outcome['transportCategory'];
            }

            $remaining = $deadline - microtime(true);

            if ($remaining <= 0.0) {
                break;
            }

            usleep((int) (min($pollIntervalMs, $remaining * 1000.0) * 1000));
        }

        return $this->stillRunningResult($last, $lastCategory);
    }

    /**
     * @return array{result: ExecutionResult, transportCategory: ?string}
     */
    private function pollOnce(string $taskId, string $contextId, ?float $remainingSeconds): array
    {
        return $this->rpcCall(
            A2aProtocol::METHOD_GET_TASK,
            ['id' => $taskId],
            $taskId,
            $contextId,
            $remainingSeconds,
        );
    }

    /**
     * One JSON-RPC round trip. Transport failures, error envelopes and
     * malformed payloads are converted into failed results (with the
     * transport category set where applicable); unexpected throwables
     * from a misbehaving transport implementation propagate loudly.
     *
     * @param array<string, mixed> $params
     *
     * @return array{result: ExecutionResult, transportCategory: ?string}
     */
    private function rpcCall(
        string $method,
        array $params,
        string $fallbackTaskId,
        string $fallbackContextId,
        ?float $remainingSeconds,
    ): array {
        $envelope = [
            'jsonrpc' => '2.0',
            'id'      => $this->nextRequestId++,
            'method'  => $method,
            'params'  => $params,
        ];

        $request = $this->requests
            ->createRequest('POST', $this->config->endpoint)
            ->withHeader('Content-Type', A2aProtocol::JSONRPC_MEDIA_TYPE)
            ->withHeader('Accept', A2aProtocol::JSONRPC_MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, $this->config->protocolVersion)
            ->withBody($this->streams->createStream(
                json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ));

        try {
            $response = $this->send($request, $remainingSeconds);
        } catch (ClientExceptionInterface $e) {
            $category = self::classifyTransportError($e);

            return [
                'result'            => $this->transportFailureResult(
                    $fallbackTaskId,
                    $fallbackContextId,
                    $category,
                    null,
                ),
                'transportCategory' => $category,
            ];
        }

        $status = $response->getStatusCode();
        $body   = (string) $response->getBody();

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = null;
        }

        if (! is_array($decoded)) {
            $category = $status >= 400 ? self::TRANSPORT_HTTP_ERROR : self::TRANSPORT_INVALID_RESPONSE;

            return [
                'result'            => $this->transportFailureResult(
                    $fallbackTaskId,
                    $fallbackContextId,
                    $category,
                    $status,
                ),
                'transportCategory' => $category,
            ];
        }

        /** @var array<array-key, mixed> $decoded */
        if (isset($decoded['error']) && is_array($decoded['error'])) {
            return [
                'result'            => $this->remoteErrorResult(
                    $decoded['error'],
                    $fallbackTaskId,
                    $fallbackContextId,
                    $status,
                ),
                'transportCategory' => null,
            ];
        }

        // Spec 4.1.6: an immediately completed SendMessage may return a
        // Message directly instead of a Task. Recognize and convert it
        // before falling through to Task extraction.
        if (isset($decoded['result']['message']) && is_array($decoded['result']['message'])) {
            $message = $decoded['result']['message'];

            // A valid Message MUST carry a non-empty "parts" array (spec 4.1.4);
            // anything else is a malformed response.
            $parts = $message['parts'] ?? null;
            if (! is_array($parts) || $parts === []) {
                return [
                    'result'            => $this->transportFailureResult(
                        $fallbackTaskId,
                        $fallbackContextId,
                        self::TRANSPORT_INVALID_RESPONSE,
                        $status,
                    ),
                    'transportCategory' => self::TRANSPORT_INVALID_RESPONSE,
                ];
            }

            return [
                'result'            => $this->messageToResult(
                    $message,
                    $fallbackTaskId,
                    $fallbackContextId,
                    $status,
                ),
                'transportCategory' => null,
            ];
        }

        $task = self::extractTask($decoded);

        if ($task === null) {
            return [
                'result'            => $this->transportFailureResult(
                    $fallbackTaskId,
                    $fallbackContextId,
                    self::TRANSPORT_INVALID_RESPONSE,
                    $status,
                ),
                'transportCategory' => self::TRANSPORT_INVALID_RESPONSE,
            ];
        }

        return [
            'result'            => $this->taskToResult($task, $fallbackTaskId, $fallbackContextId, $status),
            'transportCategory' => null,
        ];
    }

    private function send(RequestInterface $request, ?float $remainingSeconds): ResponseInterface
    {
        if ($this->http instanceof BoundedHttpClientInterface) {
            $timeout = $this->config->transportTimeoutSeconds;

            if ($remainingSeconds !== null) {
                $timeout = min($timeout, $remainingSeconds);
            }

            return $this->http->sendBounded($request, $timeout);
        }

        return $this->http->sendRequest($request);
    }

    /**
     * Tolerates both `{result: {task: {...}}}` (this package's server) and
     * a bare Task as the JSON-RPC result (spec-shaped peers).
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return array<array-key, mixed>|null
     */
    private static function extractTask(array $decoded): ?array
    {
        $result = $decoded['result'] ?? null;

        if (! is_array($result)) {
            return null;
        }

        if (isset($result['task']) && is_array($result['task'])) {
            return $result['task'];
        }

        // Bare task: must at least carry a status object.
        return isset($result['status']) || array_key_exists('id', $result) ? $result : null;
    }

    /**
     * @param array<array-key, mixed> $task
     */
    private function taskToResult(array $task, string $fallbackTaskId, string $fallbackContextId, int $httpStatus): ExecutionResult
    {
        $taskId = is_string($task['id'] ?? null) && $task['id'] !== '' ? $task['id'] : $fallbackTaskId;
        $contextId = is_string($task['contextId'] ?? null) && $task['contextId'] !== ''
            ? $task['contextId']
            : $fallbackContextId;

        /** @var array<array-key, mixed> $status */
        $status = is_array($task['status'] ?? null) ? $task['status'] : [];

        [$state, $metadata] = self::mapState($status);

        if ($httpStatus < 200 || $httpStatus >= 300) {
            $metadata[self::META_HTTP_STATUS] = $httpStatus;
        }

        $messages = [];

        if (is_array($status['message'] ?? null)) {
            $messages[] = MessageJsonCodec::decode($status['message']);
        }

        if (is_array($task['history'] ?? null)) {
            foreach ($task['history'] as $entry) {
                if (is_array($entry)) {
                    $messages[] = MessageJsonCodec::decode($entry);
                }
            }
        }

        $artifacts = [];

        if (is_array($task['artifacts'] ?? null)) {
            foreach ($task['artifacts'] as $artifact) {
                if (is_array($artifact)) {
                    $artifacts[] = $artifact;
                }
            }
        }

        /** @var array<array-key, mixed>|null $statusError */
        $statusError = is_array($status['error'] ?? null) ? $status['error'] : null;
        $error       = null;

        if ($statusError !== null && is_string($statusError['message'] ?? null) && $statusError['message'] !== '') {
            $error = A2aError::internalError($statusError['message']);
        }

        return new ExecutionResult(
            $taskId,
            $contextId,
            $state,
            $messages,
            array_values($artifacts),
            $error,
            $metadata,
        );
    }

    /**
     * Convert a Message-shaped JSON-RPC result (spec 4.1.6) into an
     * immediately completed ExecutionResult.
     *
     * The wire-level `taskId` is read from the original message payload and
     * passed explicitly into ExecutionResult, since Message does not
     * retain taskId.
     *
     * @param array<string, mixed> $message
     */
    private function messageToResult(array $message, string $fallbackTaskId, string $fallbackContextId, int $httpStatus): ExecutionResult
    {
        $taskId = is_string($message['taskId'] ?? null) && $message['taskId'] !== ''
            ? $message['taskId']
            : $fallbackTaskId;

        $contextId = is_string($message['contextId'] ?? null) && $message['contextId'] !== ''
            ? $message['contextId']
            : $fallbackContextId;

        $a2aMessage = MessageJsonCodec::decode($message);

        $metadata = [];
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $metadata[self::META_HTTP_STATUS] = $httpStatus;
        }

        return new ExecutionResult(
            $taskId,
            $contextId,
            TaskState::Completed,
            [$a2aMessage],
            [],
            null,
            $metadata,
        );
    }

    /**
     * F-A9 state mapping: recognized values (all except
     * `TASK_STATE_UNSPECIFIED`) map directly with no extra metadata; every
     * lossy case maps to `Failed` and records the bounded raw value.
     *
     * @param array<array-key, mixed> $status
     *
     * @return array{0: TaskState, 1: array<string, mixed>}
     */
    private static function mapState(array $status): array
    {
        if (! array_key_exists('state', $status) || $status['state'] === null) {
            return self::lossyState('<missing>');
        }

        $raw = $status['state'];

        if (is_string($raw)) {
            $state = TaskState::tryFrom($raw);

            if ($state !== null && $state !== TaskState::Unspecified) {
                return [$state, []];
            }

            return self::lossyState(self::capRaw($raw));
        }

        $encoded = json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::lossyState(self::capRaw(is_string($encoded) ? $encoded : '<missing>'));
    }

    /**
     * @return array{0: TaskState, 1: array<string, mixed>}
     */
    private static function lossyState(string $raw): array
    {
        return [
            TaskState::Failed,
            [
                self::META_STATE_UNMAPPED  => true,
                self::META_REMOTE_STATE_RAW => $raw,
            ],
        ];
    }

    private static function capRaw(string $raw): string
    {
        return substr($raw, 0, self::RAW_STATE_MAX_CHARS);
    }

    /**
     * @param array<array-key, mixed> $error
     */
    private function remoteErrorResult(array $error, string $fallbackTaskId, string $fallbackContextId, int $httpStatus): ExecutionResult
    {
        $message = is_string($error['message'] ?? null) && $error['message'] !== ''
            ? $error['message']
            : 'The remote agent returned an error.';

        $metadata = [self::META_HTTP_STATUS => $httpStatus];

        if (is_int($error['code'] ?? null)) {
            $metadata[self::META_REMOTE_ERROR_CODE] = $error['code'];
        } elseif (is_numeric($error['code'] ?? null)) {
            $metadata[self::META_REMOTE_ERROR_CODE] = (int) $error['code'];
        }

        $reason = self::remoteErrorReason($error);

        if ($reason !== null) {
            $metadata[self::META_REMOTE_ERROR_REASON] = $reason;
        }

        return new ExecutionResult(
            $fallbackTaskId,
            $fallbackContextId,
            TaskState::Failed,
            [Message::text($message, $fallbackContextId)],
            [],
            A2aError::internalError($message),
            $metadata,
        );
    }

    /**
     * Extracts the reason from a JSON-RPC error object's `error.data`.
     *
     * Canonical A2A v1.0 (spec 9.5): `error.data` is a list of ProtoJSON Any
     * detail objects. A google.rpc.ErrorInfo detail carries `@type`,
     * `reason`, `domain` and optional `metadata`. Only details whose `@type`
     * matches the ErrorInfo type are accepted; arbitrary objects with a
     * `reason` field are not treated as valid ErrorInfo.
     *
     * Legacy Forge format (deprecated): `error.data` is a google.rpc.Status
     * object with a `details` array containing ErrorInfo objects. Retained
     * for backward compatibility only; not the canonical A2A v1.0 format.
     *
     * @param array<array-key, mixed> $error
     */
    private static function remoteErrorReason(array $error): ?string
    {
        $data = $error['data'] ?? null;

        if (! is_array($data)) {
            return null;
        }

        // Canonical format: error.data is a list of ErrorInfo detail objects.
        if (array_is_list($data) && isset($data[0]) && is_array($data[0])) {
            foreach ($data as $detail) {
                if (! is_array($detail)) {
                    continue;
                }
                if (($detail['@type'] ?? null) !== A2aError::ERROR_INFO_TYPE) {
                    continue;
                }
                $reason = $detail['reason'] ?? null;
                if (is_string($reason) && $reason !== '') {
                    return $reason;
                }
            }

            return null;
        }

        // Legacy nested format: error.data is a google.rpc.Status object
        // with a `details` array containing ErrorInfo objects.
        if (array_key_exists('details', $data)) {
            $details = $data['details'];
            if (is_array($details) && array_is_list($details) && isset($details[0]) && is_array($details[0])) {
                $reason = $details[0]['reason'] ?? null;

                if (is_string($reason) && $reason !== '') {
                    return $reason;
                }
            }

            return null;
        }

        return null;
    }

    private function transportFailureResult(
        string $taskId,
        string $contextId,
        string $category,
        ?int $httpStatus,
    ): ExecutionResult {
        $message = match ($category) {
            self::TRANSPORT_TIMEOUT => 'Transport timeout while contacting the remote agent; the remote task, if any, was not cancelled.',
            self::TRANSPORT_RESPONSE_TOO_LARGE => 'The remote agent response exceeded the transport size limit.',
            self::TRANSPORT_INVALID_RESPONSE => 'The remote agent returned an invalid response.',
            self::TRANSPORT_HTTP_ERROR => 'The remote agent answered with an HTTP error without a protocol error body.',
            default => 'Transport failure while contacting the remote agent.',
        };

        $metadata = [self::META_TRANSPORT_ERROR => $category];

        if ($httpStatus !== null && ($httpStatus < 200 || $httpStatus >= 300)) {
            $metadata[self::META_HTTP_STATUS] = $httpStatus;
        }

        return new ExecutionResult(
            $taskId,
            $contextId,
            TaskState::Failed,
            [Message::text($message, $contextId)],
            [],
            A2aError::internalError($message),
            $metadata,
        );
    }

    private function stillRunningResult(ExecutionResult $last, ?string $lastTransportCategory): ExecutionResult
    {
        $metadata = $last->metadata;
        $metadata[self::META_STILL_RUNNING] = true;

        if ($lastTransportCategory !== null) {
            $metadata[self::META_TRANSPORT_ERROR] = $lastTransportCategory;
        }

        $messages = $last->messages;

        if ($messages === []) {
            $messages[] = Message::text(
                sprintf(
                    'Remote task "%s" is still running (last state "%s"); it was not cancelled.',
                    $last->taskId,
                    $last->state->value,
                ),
                $last->contextId,
            );
        }

        return new ExecutionResult(
            $last->taskId,
            $last->contextId,
            $last->state,
            $messages,
            $last->artifacts,
            null,
            $metadata,
        );
    }

    private static function classifyTransportError(ClientExceptionInterface $exception): string
    {
        if ($exception instanceof ResponseSizeExceededException) {
            return self::TRANSPORT_RESPONSE_TOO_LARGE;
        }

        $chain = $exception;

        while ($chain !== null) {
            if (preg_match('/timed?\s*out|timeout/i', $chain->getMessage()) === 1) {
                return self::TRANSPORT_TIMEOUT;
            }

            $chain = $chain->getPrevious();
        }

        return self::TRANSPORT_CONNECTION;
    }

    private static function assertPositiveFinite(float $value, string $label): void
    {
        if (! is_finite($value) || $value <= 0.0) {
            throw new InvalidArgumentException(sprintf('%s must be a finite number greater than zero.', $label));
        }
    }

    /**
     * The wire `message` object: CORE role vocabulary (`user`/`agent`)
     * maps to the protocol roles (`ROLE_USER`/`ROLE_AGENT`); the
     * idempotency/message id comes from the request or the override.
     */
    private function wireMessage(ExecutionRequest $request, ?string $messageIdOverride): array
    {
        $message = $request->message;

        $wire = [
            'messageId' => $messageIdOverride ?? $message->messageId,
            'contextId' => $message->contextId,
            'role'      => self::wireRole($message->role->value),
            'parts'     => array_values($message->parts),
        ];

        if ($request->taskId !== null && $request->taskId !== '') {
            $wire['taskId'] = $request->taskId;
        }

        if ($message->metadata !== []) {
            $wire['metadata'] = $message->metadata;
        }

        return $wire;
    }

    private static function wireRole(string $role): string
    {
        return match (strtoupper($role)) {
            'AGENT', A2aProtocol::ROLE_AGENT => A2aProtocol::ROLE_AGENT,
            default => A2aProtocol::ROLE_USER,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function sendMessageParams(ExecutionRequest $request, ?string $messageIdOverride, bool $returnImmediately): array
    {
        $params = ['message' => $this->wireMessage($request, $messageIdOverride)];

        $configuration = [];

        if ($returnImmediately) {
            $configuration['returnImmediately'] = true;
        }

        if ($request->acceptedOutputModes !== []) {
            $configuration['acceptedOutputModes'] = array_values($request->acceptedOutputModes);
        }

        if ($configuration !== []) {
            $params['configuration'] = $configuration;
        }

        // Filter keeps the params shape honest even if a future edit adds
        // an empty branch above.
        return array_filter($params, static fn (mixed $value): bool => $value !== null);
    }
}
