<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Client\Http\SseFrameTooLargeException;
use A2aForge\Client\Http\SseParseException;
use A2aForge\Client\Http\SseParser;
use A2aForge\Client\Http\StreamTransportException;
use A2aForge\Client\Http\StreamingHttpTransportInterface;
use A2aForge\Core\A2aError;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\StreamingA2aClientInterface;
use A2aForge\Core\TaskSubscriptionClientInterface;
use InvalidArgumentException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

use function array_is_list;
use function array_values;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function preg_match;
use function sprintf;
use function str_contains;
use function strtolower;

use const JSON_THROW_ON_ERROR;

/**
 * Shared streaming consumption for the per-binding streaming
 * clients ({@see StreamingJsonRpcA2aClient}, {@see RestStreamingA2aClient}).
 *
 * Both bindings deliver Server-Sent Events whose `data:` payload
 * is one StreamResponse (bare for REST, inside a JSON-RPC
 * envelope for JSON-RPC); the subclasses differ only in request
 * construction and that unwrapping ({@see unwrapFrame()}).
 *
 * Semantics mirror the blocking client's honesty rules: remote
 * outcomes never throw — HTTP errors, mid-stream protocol errors,
 * transport failures and malformed frames become `Failed` results
 * with the same categorized metadata vocabulary
 * ({@see JsonRpcA2aClient}). When the sink reports cancellation
 * via {@see ExecutionEventSink::isCancelRequested()} the transport
 * is closed and the last observed state is returned with
 * `a2a.still_running` metadata (client-side unsubscribe only; the
 * remote task is never cancelled by this client). A stream that
 * ends without a terminal frame is likewise still-running, never
 * a fabricated failure.
 *
 * The idle timeout is the configured
 * `transportTimeoutSeconds`: a peer that pauses longer than that
 * between frames surfaces as a transport timeout result. There
 * is no overall deadline by default — long-running tasks stream
 * until terminal, sink cancellation, or idle timeout.
 */
abstract class AbstractStreamingA2aClient implements StreamingA2aClientInterface, TaskSubscriptionClientInterface
{
    private const ERROR_BODY_MAX_BYTES = 65_536;

    public function __construct(
        protected readonly ClientConfig $config,
        protected readonly StreamingHttpTransportInterface $transport,
        protected readonly RequestFactoryInterface $requests,
        protected readonly StreamFactoryInterface $streams,
    ) {
    }

    #[Override]
    final public function streamMessage(ExecutionRequest $request, ExecutionEventSink $events): ExecutionResult
    {
        return $this->consume(
            $this->buildStreamRequest($request),
            $events,
            $request->taskId ?? '',
            $request->message->contextId,
        );
    }

    #[Override]
    final public function subscribeToTask(string $taskId, string $contextId, ExecutionEventSink $events): ExecutionResult
    {
        return $this->consume(
            $this->buildSubscribeRequest($taskId),
            $events,
            $taskId,
            $contextId,
        );
    }

    abstract protected function buildStreamRequest(ExecutionRequest $request): RequestInterface;

    abstract protected function buildSubscribeRequest(string $taskId): RequestInterface;

    /**
     * Unwraps one decoded SSE payload into its StreamResponse
     * frame, per binding.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     *
     * @throws RemoteStreamErrorException When the payload is a protocol error.
     * @throws InvalidArgumentException   When the payload has no usable frame.
     */
    abstract protected function unwrapFrame(array $payload): array;

    /**
     * The wire `message` object, identical to the blocking client's
     * mapping (CORE role vocabulary to protocol roles).
     *
     * @return array<string, mixed>
     */
    protected function wireMessage(ExecutionRequest $request): array
    {
        $message = $request->message;

        $wire = [
            'messageId' => $message->messageId,
            'contextId' => $message->contextId,
            'role'      => self::wireRole($message->role),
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

    /**
     * `configuration` object (acceptedOutputModes only; streaming
     * never sends returnImmediately), or null when empty.
     *
     * @return array<string, mixed>|null
     */
    protected function wireConfiguration(ExecutionRequest $request): ?array
    {
        if ($request->acceptedOutputModes === []) {
            return null;
        }

        return ['acceptedOutputModes' => array_values($request->acceptedOutputModes)];
    }

    private function consume(
        RequestInterface $request,
        ExecutionEventSink $sink,
        string $fallbackTaskId,
        string $fallbackContextId,
    ): ExecutionResult {
        try {
            $response = $this->transport->sendStream(
                $request,
                $this->config->transportTimeoutSeconds,
                $this->config->overallTimeoutSeconds,
            );
        } catch (ClientExceptionInterface $e) {
            return $this->transportFailureResult(
                $fallbackTaskId,
                $fallbackContextId,
                self::classifyTransportError($e),
                null,
            );
        }

        try {
            $status = $response->statusCode();
            $isSse  = str_contains(strtolower($response->headerLine('Content-Type')), 'text/event-stream');

            // Protocol errors may arrive with any status: JSON-RPC
            // errors are HTTP 200 envelopes, REST errors carry their
            // HTTP status. A non-SSE body is therefore first checked
            // for a protocol error before it degrades to a transport
            // category (invalid response on 2xx, HTTP error otherwise).
            if ($status < 200 || $status >= 300 || ! $isSse) {
                return $this->errorBodyResult($response->chunks(), $status, $isSse, $fallbackTaskId, $fallbackContextId);
            }

            $decoder = new StreamFrameDecoder($fallbackTaskId, $fallbackContextId);
            $parser  = new SseParser();

            try {
                foreach ($response->chunks() as $chunk) {
                    foreach ($parser->feed($chunk) as $sseEvent) {
                        $result = $this->consumeEvent($sseEvent->data, $decoder, $sink, $status);
                        if ($result !== null) {
                            return $result;
                        }
                    }
                }

                $parser->finish();
            } catch (SseFrameTooLargeException) {
                return $this->failureResult(
                    $decoder->taskId !== '' ? $decoder->taskId : $fallbackTaskId,
                    $decoder->contextId !== '' ? $decoder->contextId : $fallbackContextId,
                    JsonRpcA2aClient::TRANSPORT_RESPONSE_TOO_LARGE,
                    'A streamed frame exceeded the SSE parser size limit.',
                    $status,
                );
            } catch (SseParseException) {
                return $this->failureResult(
                    $decoder->taskId !== '' ? $decoder->taskId : $fallbackTaskId,
                    $decoder->contextId !== '' ? $decoder->contextId : $fallbackContextId,
                    JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
                    'The remote agent stream contained a malformed or unterminated SSE frame.',
                    $status,
                );
            } catch (ClientExceptionInterface $e) {
                return $this->failureResult(
                    $decoder->taskId !== '' ? $decoder->taskId : $fallbackTaskId,
                    $decoder->contextId !== '' ? $decoder->contextId : $fallbackContextId,
                    self::classifyTransportError($e),
                    'Transport failure while streaming from the remote agent.',
                    $status,
                );
            }

            $last = $decoder->lastResult();

            if ($last === null) {
                $last = new ExecutionResult(
                    $decoder->taskId !== '' ? $decoder->taskId : $fallbackTaskId,
                    $decoder->contextId !== '' ? $decoder->contextId : $fallbackContextId,
                    A2aTaskState::Submitted,
                );
            }

            return $this->stillRunningResult($last, null);
        } finally {
            $response->close();
        }
    }

    /**
     * One SSE payload: decode, unwrap, apply to the decoder, push
     * to the sink. Returns a final result when consumption must
     * stop (terminal frame, sink cancellation, protocol error,
     * invalid frame); null to continue.
     */
    private function consumeEvent(string $data, StreamFrameDecoder $decoder, ExecutionEventSink $sink, int $httpStatus): ?ExecutionResult
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = null;
        }

        if (! is_array($decoded)) {
            return $this->failureResult(
                $decoder->taskId,
                $decoder->contextId,
                JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
                'The remote agent streamed a non-JSON frame.',
                $httpStatus,
            );
        }

        /** @var array<array-key, mixed> $decoded */
        try {
            $frame = $this->unwrapFrame($decoded);
        } catch (RemoteStreamErrorException $e) {
            return $this->remoteErrorResult(
                $e->error,
                $decoder->taskId !== '' ? $decoder->taskId : '',
                $decoder->contextId,
                $httpStatus,
            );
        } catch (InvalidArgumentException) {
            return $this->failureResult(
                $decoder->taskId,
                $decoder->contextId,
                JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
                'The remote agent streamed a frame without a StreamResponse payload.',
                $httpStatus,
            );
        }

        try {
            $event = $decoder->apply($frame);
        } catch (InvalidArgumentException) {
            return $this->failureResult(
                $decoder->taskId,
                $decoder->contextId,
                JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
                'The remote agent streamed a structurally invalid frame.',
                $httpStatus,
            );
        }

        if ($event !== null) {
            try {
                $sink->onEvent($event);
            } catch (Throwable $sinkError) {
                // A caller-owned sink failed to consume a streamed event.
                // This is a local delivery failure, not a remote task
                // failure: the last observed remote state is preserved,
                // the result carries a distinct transport-error category
                // so the caller can distinguish it from a normal
                // still-running task, and bounded diagnostic metadata is
                // attached for diagnosis. The response is closed by the
                // enclosing finally block.
                $last = $decoder->lastResult()
                    ?? new ExecutionResult($decoder->taskId, $decoder->contextId, A2aTaskState::Submitted);

                $sinkMetadata = array_merge($last->metadata, [
                    JsonRpcA2aClient::META_TRANSPORT_ERROR => JsonRpcA2aClient::TRANSPORT_SINK_FAILURE,
                    'a2a.sink_exception_class'  => get_class($sinkError),
                    'a2a.sink_exception_message' => self::boundedSinkMessage($sinkError->getMessage()),
                ]);

                $sinkResult = new ExecutionResult(
                    $last->taskId,
                    $last->contextId,
                    $last->state,
                    $last->messages,
                    $last->artifacts,
                    $last->error,
                    $sinkMetadata,
                );

                return $this->stillRunningResult($sinkResult, null);
            }

            if ($sink->isCancelRequested() && ! $decoder->isTerminal()) {
                $last = $decoder->lastResult()
                    ?? new ExecutionResult($decoder->taskId, $decoder->contextId, A2aTaskState::Submitted);

                return $this->stillRunningResult($last, null);
            }
        }

        if ($decoder->isTerminal()) {
            return $decoder->lastResult()
                ?? new ExecutionResult($decoder->taskId, $decoder->contextId, A2aTaskState::Submitted);
        }

        return null;
    }

    /**
     * Non-SSE response (any status): a protocol error body becomes
     * a remote-error result; anything else degrades honestly — a
     * 2xx without an event-stream body is an invalid response, a
     * non-2xx without a protocol body is a plain HTTP error.
     *
     * @param iterable<string> $chunks
     */
    private function errorBodyResult(
        iterable $chunks,
        int $status,
        bool $isSse,
        string $fallbackTaskId,
        string $fallbackContextId,
    ): ExecutionResult {
        $body = '';

        try {
            foreach ($chunks as $chunk) {
                $body .= $chunk;
                if (strlen($body) >= self::ERROR_BODY_MAX_BYTES) {
                    break;
                }
            }
        } catch (Throwable) {
            // The status code is the honest signal; an unreadable
            // error body degrades to a plain HTTP error result.
            $body = '';
        }

        /** @var mixed $decoded */
        $decoded = null;
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = null;
        }

        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            /** @var array<string, mixed> $error */
            $error = $decoded['error'];

            return $this->remoteErrorResult($error, $fallbackTaskId, $fallbackContextId, $status);
        }

        if ($status >= 200 && $status < 300 && ! $isSse) {
            return $this->failureResult(
                $fallbackTaskId,
                $fallbackContextId,
                JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
                'The remote agent answered a streaming request without an event-stream body.',
                $status,
            );
        }

        return $this->failureResult(
            $fallbackTaskId,
            $fallbackContextId,
            JsonRpcA2aClient::TRANSPORT_HTTP_ERROR,
            'The remote agent answered a streaming request with an HTTP error without a protocol error body.',
            $status,
        );
    }

    /**
     * Accepts both protocol error shapes: JSON-RPC
     * (`code` = RPC code, reason under `data`) and REST
     * google.rpc.Status (`code` = HTTP status, reason under
     * `details[0].reason` or `status`).
     *
     * @param array<string, mixed> $error
     */
    private function remoteErrorResult(array $error, string $fallbackTaskId, string $fallbackContextId, int $httpStatus): ExecutionResult
    {
        $message = is_string($error['message'] ?? null) && $error['message'] !== ''
            ? $error['message']
            : 'The remote agent returned an error.';

        $metadata = [JsonRpcA2aClient::META_HTTP_STATUS => $httpStatus];

        if (is_int($error['code'] ?? null)) {
            $metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE] = $error['code'];
        } elseif (is_numeric($error['code'] ?? null)) {
            $metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE] = (int) $error['code'];
        }

        $reason = self::remoteErrorReason($error);
        if ($reason !== null) {
            $metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON] = $reason;
        }

        return new ExecutionResult(
            $fallbackTaskId,
            $fallbackContextId,
            A2aTaskState::Failed,
            [A2aMessage::text($message, $fallbackContextId)],
            [],
            A2aError::internalError($message),
            $metadata,
        );
    }

    /**
     * @param array<string, mixed> $error
     */
    private static function remoteErrorReason(array $error): ?string
    {
        $data = is_array($error['data'] ?? null) ? $error['data'] : null;

        if ($data !== null) {
            $details = is_array($data['details'] ?? null) ? $data['details'] : [];

            if (array_is_list($details) && isset($details[0]) && is_array($details[0])) {
                $reason = $details[0]['reason'] ?? null;
                if (is_string($reason) && $reason !== '') {
                    return $reason;
                }
            }

            $status = $data['status'] ?? null;

            return is_string($status) && $status !== '' ? $status : null;
        }

        $details = is_array($error['details'] ?? null) ? $error['details'] : [];

        if (array_is_list($details) && isset($details[0]) && is_array($details[0])) {
            $reason = $details[0]['reason'] ?? null;
            if (is_string($reason) && $reason !== '') {
                return $reason;
            }
        }

        $status = $error['status'] ?? null;

        return is_string($status) && $status !== '' ? $status : null;
    }

    private function transportFailureResult(string $taskId, string $contextId, string $category, ?int $httpStatus): ExecutionResult
    {
        $message = match ($category) {
            JsonRpcA2aClient::TRANSPORT_TIMEOUT =>
                'Transport timeout while contacting the remote agent; the remote task, if any, was not cancelled.',
            JsonRpcA2aClient::TRANSPORT_RESPONSE_TOO_LARGE => 'The remote agent response exceeded the transport size limit.',
            JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE => 'The remote agent returned an invalid response.',
            JsonRpcA2aClient::TRANSPORT_HTTP_ERROR => 'The remote agent answered with an HTTP error without a protocol error body.',
            JsonRpcA2aClient::TRANSPORT_SINK_FAILURE =>
                'The event sink failed to consume a streamed event; the remote task state is unchanged.',
            default => 'Transport failure while contacting the remote agent.',
        };

        return $this->failureResult($taskId, $contextId, $category, $message, $httpStatus);
    }

    private function failureResult(
        string $taskId,
        string $contextId,
        string $category,
        string $message,
        ?int $httpStatus,
    ): ExecutionResult {
        $metadata = [JsonRpcA2aClient::META_TRANSPORT_ERROR => $category];

        if ($httpStatus !== null && ($httpStatus < 200 || $httpStatus >= 300)) {
            $metadata[JsonRpcA2aClient::META_HTTP_STATUS] = $httpStatus;
        }

        return new ExecutionResult(
            $taskId,
            $contextId,
            A2aTaskState::Failed,
            [A2aMessage::text($message, $contextId)],
            [],
            A2aError::internalError($message),
            $metadata,
        );
    }

    private function stillRunningResult(ExecutionResult $last, ?string $lastTransportCategory): ExecutionResult
    {
        $metadata = $last->metadata;
        $metadata[JsonRpcA2aClient::META_STILL_RUNNING] = true;

        if ($lastTransportCategory !== null) {
            $metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] = $lastTransportCategory;
        }

        $messages = $last->messages;

        if ($messages === []) {
            $messages[] = A2aMessage::text(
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
        // StreamTransportException carries a stable machine-readable
        // category; use it directly instead of matching on message text.
        if ($exception instanceof StreamTransportException) {
            return match ($exception->category) {
                StreamTransportException::CATEGORY_OVERALL_DEADLINE,
                StreamTransportException::CATEGORY_IDLE_READ => JsonRpcA2aClient::TRANSPORT_TIMEOUT,
                default => JsonRpcA2aClient::TRANSPORT_CONNECTION,
            };
        }

        $chain = $exception;

        while ($chain !== null) {
            if (preg_match('/timed?\s*out|timeout/i', $chain->getMessage()) === 1) {
                return JsonRpcA2aClient::TRANSPORT_TIMEOUT;
            }

            $chain = $chain->getPrevious();
        }

        return JsonRpcA2aClient::TRANSPORT_CONNECTION;
    }

    private static function wireRole(string $role): string
    {
        return match (strtoupper($role)) {
            'AGENT', A2aProtocol::ROLE_AGENT => A2aProtocol::ROLE_AGENT,
            default => A2aProtocol::ROLE_USER,
        };
    }

    /**
     * Truncate and sanitize a sink exception message for safe inclusion
     * in result metadata. Bounded to 256 bytes; newlines are collapsed
     * so a single log line cannot be injected through the message.
     *
     * @param string $message Raw exception message from the caller's sink.
     */
    private static function boundedSinkMessage(string $message): string
    {
        $sanitized = str_replace(["\r", "\n", "\0"], ' ', $message);

        if (strlen($sanitized) > 256) {
            $sanitized = substr($sanitized, 0, 256) . '…';
        }

        return $sanitized;
    }
}
