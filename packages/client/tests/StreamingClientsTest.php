<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests;

use A2aForge\Client\Http\StreamedHttpResponse;
use A2aForge\Client\Http\StreamTransportException;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Client\Protocol\RestStreamingA2aClient;
use A2aForge\Client\Protocol\StreamingJsonRpcA2aClient;
use A2aForge\Client\Protocol\Tests\Support\CollectingSink;
use A2aForge\Client\Protocol\Tests\Support\FakeStreamingTransport;
use A2aForge\Client\Protocol\Tests\Support\FakeTransportException;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

final class StreamingClientsTest extends TestCase
{
    private static function config(): ClientConfig
    {
        return ClientConfig::fromArray([
            'endpoint'                 => 'http://127.0.0.1:8080/a2a',
            'transport_timeout_seconds' => 7,
        ]);
    }

    private static function jsonRpcClient(FakeStreamingTransport $transport): StreamingJsonRpcA2aClient
    {
        return new StreamingJsonRpcA2aClient(
            self::config(),
            $transport,
            new RequestFactory(),
            new StreamFactory(),
        );
    }

    private static function restClient(FakeStreamingTransport $transport): RestStreamingA2aClient
    {
        return new RestStreamingA2aClient(
            self::config(),
            $transport,
            new RequestFactory(),
            new StreamFactory(),
        );
    }

    private static function streamed(string $body, int $status = 200, string $contentType = 'text/event-stream'): StreamedHttpResponse
    {
        $response = (new ResponseFactory())->createResponse($status)
            ->withHeader('Content-Type', $contentType)
            ->withBody((new StreamFactory())->createStream($body));

        return new StreamedHttpResponse($response);
    }

    private static function request(string $text = 'do the thing'): ExecutionRequest
    {
        return new ExecutionRequest(A2aMessage::text($text, 'ctx-1', 'msg-1'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function taskFrame(string $state): array
    {
        return ['task' => [
            'id'        => 'task-1',
            'contextId' => 'ctx-1',
            'status'    => ['state' => $state, 'timestamp' => '2026-12-14T00:00:00.000Z'],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function statusFrame(string $state, bool $final): array
    {
        return ['statusUpdate' => [
            'taskId'    => 'task-1',
            'contextId' => 'ctx-1',
            'status'    => ['state' => $state, 'timestamp' => '2026-12-14T00:00:00.000Z'],
            'final'     => $final,
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function artifactFrame(string $text, bool $append = false, string $artifactId = 'art-1'): array
    {
        return ['artifactUpdate' => [
            'taskId'    => 'task-1',
            'contextId' => 'ctx-1',
            'artifact'  => [
                'artifactId' => $artifactId,
                'name'       => 'assistant',
                'parts'      => [['text' => $text]],
            ],
            'append'    => $append,
            'lastChunk' => ! $append,
        ]];
    }

    /**
     * @param list<array<array-key, mixed>> $frames
     */
    private static function rpcSse(array $frames): string
    {
        $sse = '';
        foreach ($frames as $frame) {
            $sse .= 'data: ' . json_encode(
                ['jsonrpc' => '2.0', 'id' => 1, 'result' => $frame],
                JSON_THROW_ON_ERROR,
            ) . "\n\n";
        }

        return $sse;
    }

    /**
     * @param list<array<array-key, mixed>> $frames
     */
    private static function restSse(array $frames): string
    {
        $sse = '';
        foreach ($frames as $frame) {
            $sse .= 'data: ' . json_encode($frame, JSON_THROW_ON_ERROR) . "\n\n";
        }

        return $sse;
    }

    #[Test]
    public function jsonRpcStreamDeliversEventsAndAccumulatesResult(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_WORKING', false),
                self::artifactFrame('Hello'),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);
        $sink = new CollectingSink();

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), $sink);

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('task-1', $result->taskId);
        self::assertSame('ctx-1', $result->contextId);
        self::assertSame('Hello', $result->text());
        self::assertCount(1, $result->artifacts);

        self::assertCount(3, $sink->events);
        self::assertSame(ExecutionEventType::StateChanged, $sink->events[0]->type);
        self::assertSame(A2aTaskState::Working, $sink->events[0]->state);
        self::assertSame(ExecutionEventType::ArtifactUpdate, $sink->events[1]->type);
        self::assertSame(ExecutionEventType::StateChanged, $sink->events[2]->type);
        self::assertSame(A2aTaskState::Completed, $sink->events[2]->state);

        $request = $transport->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('text/event-stream', $request->getHeaderLine('Accept'));
        self::assertSame('1.0', $request->getHeaderLine('A2A-Version'));

        /** @var array<string, mixed> $envelope */
        $envelope = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('SendStreamingMessage', $envelope['method']);
        self::assertSame('do the thing', $envelope['params']['message']['parts'][0]['text']);

        self::assertSame(7.0, $transport->timeouts[0]['idle']);
        self::assertNull($transport->timeouts[0]['overall']);
    }

    #[Test]
    public function jsonRpcStreamAppendChunksMergeIntoOneArtifactAndMessage(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::artifactFrame('Hel', true),
                self::artifactFrame('lo', true),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame('Hello', $result->text());
        self::assertCount(1, $result->artifacts);
        self::assertCount(2, $result->artifacts[0]['parts']);
    }

    #[Test]
    public function jsonRpcStreamReplacingArtifactSupersedesText(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::artifactFrame('first'),
                self::artifactFrame('second'),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame('second', $result->text());
        self::assertCount(1, $result->artifacts);
    }

    #[Test]
    public function sinkCancellationClosesTransportAndReturnsStillRunning(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_WORKING', false),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);
        $sink = new CollectingSink(cancelAfterEvents: 1);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), $sink);

        self::assertSame(A2aTaskState::Working, $result->state);
        self::assertTrue($result->metadata[JsonRpcA2aClient::META_STILL_RUNNING]);
        self::assertCount(1, $sink->events);
        self::assertTrue($transport->issued[0]->isClosed());
    }

    #[Test]
    public function streamEndingWithoutTerminalFrameIsStillRunning(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([self::taskFrame('TASK_STATE_SUBMITTED')])),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Submitted, $result->state);
        self::assertTrue($result->metadata[JsonRpcA2aClient::META_STILL_RUNNING]);
    }

    #[Test]
    public function unknownStreamedStateMapsLosslesslyToFailed(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_FROM_THE_FUTURE', true),
            ])),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertTrue($result->metadata[JsonRpcA2aClient::META_STATE_UNMAPPED]);
        self::assertSame('TASK_STATE_FROM_THE_FUTURE', $result->metadata[JsonRpcA2aClient::META_REMOTE_STATE_RAW]);
    }

    #[Test]
    public function midStreamProtocolErrorBecomesCategorizedFailure(): void
    {
        $errorFrame = 'data: ' . json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'error'   => [
                'code'    => -32004,
                'message' => 'Unsupported operation.',
                'data'    => [
                    'code'    => 501,
                    'status'  => 'UNSUPPORTED_OPERATION',
                    'details' => [['reason' => 'UNSUPPORTED_OPERATION']],
                ],
            ],
        ], JSON_THROW_ON_ERROR) . "\n\n";

        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([self::taskFrame('TASK_STATE_SUBMITTED')]) . $errorFrame),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('task-1', $result->taskId);
        self::assertSame(-32004, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertSame('UNSUPPORTED_OPERATION', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
    }

    #[Test]
    public function nonJsonFrameIsInvalidResponseFailure(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed("data: not-json\n\n"),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function nonEventStreamSuccessIsInvalidResponseFailure(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed('{}', 200, 'application/json'),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function transportFailureOnSendIsCategorizedResultNotException(): void
    {
        $transport = new FakeStreamingTransport([FakeTransportException::timedOut()]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_TIMEOUT,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function jsonRpcSubscribeStartsFromSnapshotWithoutSinkEvent(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_WORKING'),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);
        $sink = new CollectingSink();

        $result = self::jsonRpcClient($transport)->subscribeToTask('task-1', 'ctx-1', $sink);

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertCount(1, $sink->events);
        self::assertSame(A2aTaskState::Completed, $sink->events[0]->state);

        /** @var array<string, mixed> $envelope */
        $envelope = json_decode((string) $transport->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('SubscribeToTask', $envelope['method']);
        self::assertSame('task-1', $envelope['params']['id']);
    }

    #[Test]
    public function jsonRpcSubscribeErrorEnvelopeOnHttp200KeepsRemoteErrorMetadata(): void
    {
        // The production JSON-RPC handler answers protocol errors
        // with HTTP 200 and a JSON-RPC error envelope — the client
        // must read the protocol error, not degrade to invalid.
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'error'   => [
                'code'    => -32004,
                'message' => 'Task is already in a terminal state.',
                'data'    => [
                    'code'    => 405,
                    'status'  => 'FAILED_PRECONDITION',
                    'message' => 'Task is already in a terminal state.',
                    'details' => [['reason' => 'UNSUPPORTED_OPERATION']],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $transport = new FakeStreamingTransport([
            self::streamed($body, 200, 'application/json'),
        ]);

        $result = self::jsonRpcClient($transport)->subscribeToTask('task-1', 'ctx-1', new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(-32004, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertSame('UNSUPPORTED_OPERATION', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
    }

    #[Test]
    public function jsonRpcSubscribeMissingTaskKeepsRemoteErrorMetadata(): void
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'error'   => [
                'code'    => -32001,
                'message' => 'Task not found: task-9',
                'data'    => [
                    'code'    => 404,
                    'status'  => 'NOT_FOUND',
                    'message' => 'Task not found: task-9',
                    'details' => [['reason' => 'TASK_NOT_FOUND']],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $transport = new FakeStreamingTransport([
            self::streamed($body, 404, 'application/json'),
        ]);

        $result = self::jsonRpcClient($transport)->subscribeToTask('task-9', 'ctx-1', new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('task-9', $result->taskId);
        self::assertSame(-32001, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertSame('TASK_NOT_FOUND', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
        self::assertSame(404, $result->metadata[JsonRpcA2aClient::META_HTTP_STATUS]);
    }

    #[Test]
    public function restStreamPostsToMessageStreamPathWithBareFrames(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::restSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::artifactFrame('rest answer'),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);
        $sink = new CollectingSink();

        $result = self::restClient($transport)->streamMessage(self::request(), $sink);

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('rest answer', $result->text());
        self::assertCount(2, $sink->events);

        $request = $transport->requests[0];
        self::assertSame('http://127.0.0.1:8080/a2a/message:stream', (string) $request->getUri());
        self::assertSame('application/a2a+json', $request->getHeaderLine('Content-Type'));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('message', $body);
        self::assertArrayNotHasKey('method', $body);
        self::assertArrayNotHasKey('jsonrpc', $body);
    }

    #[Test]
    public function restSubscribeUsesGetSubscribePath(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::restSse([
                self::taskFrame('TASK_STATE_WORKING'),
                self::statusFrame('TASK_STATE_FAILED', true),
            ])),
        ]);

        $result = self::restClient($transport)->subscribeToTask('task-1', 'ctx-1', new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);

        $request = $transport->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('http://127.0.0.1:8080/a2a/tasks/task-1:subscribe', (string) $request->getUri());
    }

    #[Test]
    public function restSubscribeMissingTaskReadsGoogleRpcErrorBody(): void
    {
        $body = json_encode(['error' => [
            'code'    => 404,
            'status'  => 'NOT_FOUND',
            'message' => 'Task not found: task-9',
            'details' => [['reason' => 'TASK_NOT_FOUND', 'domain' => 'a2a']],
        ]], JSON_THROW_ON_ERROR);

        $transport = new FakeStreamingTransport([
            self::streamed($body, 404, 'application/a2a+json'),
        ]);

        $result = self::restClient($transport)->subscribeToTask('task-9', 'ctx-1', new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('TASK_NOT_FOUND', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
        self::assertSame(404, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertSame(404, $result->metadata[JsonRpcA2aClient::META_HTTP_STATUS]);
    }

    #[Test]
    public function restSubscribeTerminalTaskMapsUnsupportedOperation(): void
    {
        $body = json_encode(['error' => [
            'code'    => 501,
            'status'  => 'UNSUPPORTED_OPERATION',
            'message' => 'Task is already in a terminal state.',
            'details' => [['reason' => 'UNSUPPORTED_OPERATION', 'domain' => 'a2a']],
        ]], JSON_THROW_ON_ERROR);

        $transport = new FakeStreamingTransport([
            self::streamed($body, 501, 'application/a2a+json'),
        ]);

        $result = self::restClient($transport)->subscribeToTask('task-1', 'ctx-1', new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('UNSUPPORTED_OPERATION', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
    }

    /**
     * A sink that throws on every onEvent call, recording the event first.
     */
    private static function throwingSink(int $throwOnEventNumber): ExecutionEventSink
    {
        return new class ($throwOnEventNumber) implements ExecutionEventSink {
            public int $delivered = 0;

            public function __construct(
                private int $throwOnEventNumber,
            ) {
            }

            public function onEvent(ExecutionEvent $event): void
            {
                $this->delivered++;
                if ($this->delivered >= $this->throwOnEventNumber) {
                    throw new \RuntimeException('sink failure on event ' . $this->delivered);
                }
            }

            public function isCancelRequested(): bool
            {
                return false;
            }
        };
    }

    #[Test]
    public function jsonRpcSinkThrowsOnFirstEventIsSinkFailureNotStillRunning(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_WORKING', false),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);

        $sink = self::throwingSink(1);

        $result = self::jsonRpcClient($transport)->streamMessage(
            self::request(),
            $sink,
        );

        // The sink threw on the first event: result is not an ordinary
        // still-running result — it carries the sink_failure category.
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_SINK_FAILURE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] ?? null,
        );
        self::assertNotSame(A2aTaskState::Failed, $result->state, 'remote task must not be misrepresented as failed');
        self::assertSame('task-1', $result->taskId);
        self::assertSame(1, $sink->delivered);
    }

    #[Test]
    public function jsonRpcSinkThrowsAfterMultipleEventsIsSinkFailure(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_WORKING', false),
                self::artifactFrame('chunk1'),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);

        $sink = self::throwingSink(3);

        $result = self::jsonRpcClient($transport)->streamMessage(
            self::request(),
            $sink,
        );

        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_SINK_FAILURE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] ?? null,
        );
        self::assertSame(A2aTaskState::Completed, $result->state, 'last observed remote state preserved');
        self::assertSame(3, $sink->delivered);
        self::assertStringContainsString('sink failure', $result->metadata['a2a.sink_exception_message'] ?? '');
        self::assertStringContainsString('RuntimeException', $result->metadata['a2a.sink_exception_class'] ?? '');
    }

    #[Test]
    public function jsonRpcSinkFailureClosesResponse(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::rpcSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_WORKING', false),
            ])),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(
            self::request(),
            self::throwingSink(1),
        );

        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_SINK_FAILURE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] ?? null,
        );
        self::assertTrue($transport->issued[0]->isClosed(), 'response body must be closed after sink failure');
    }

    #[Test]
    public function restSinkThrowsOnFirstEventIsSinkFailureNotStillRunning(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::restSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_WORKING', false),
            ])),
        ]);

        $result = self::restClient($transport)->streamMessage(
            self::request(),
            self::throwingSink(1),
        );

        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_SINK_FAILURE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] ?? null,
        );
        self::assertNotSame(A2aTaskState::Failed, $result->state, 'remote task must not be misrepresented as failed');
        self::assertSame(A2aTaskState::Working, $result->state);
    }

    #[Test]
    public function restSinkThrowsAfterMultipleEventsIsSinkFailure(): void
    {
        $transport = new FakeStreamingTransport([
            self::streamed(self::restSse([
                self::taskFrame('TASK_STATE_SUBMITTED'),
                self::statusFrame('TASK_STATE_WORKING', false),
                self::artifactFrame('chunk1'),
                self::statusFrame('TASK_STATE_COMPLETED', true),
            ])),
        ]);

        $result = self::restClient($transport)->streamMessage(
            self::request(),
            self::throwingSink(3),
        );

        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_SINK_FAILURE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] ?? null,
        );
        self::assertSame(A2aTaskState::Completed, $result->state, 'last observed remote state preserved');
        self::assertStringContainsString('sink failure', $result->metadata['a2a.sink_exception_message'] ?? '');
        self::assertStringContainsString('RuntimeException', $result->metadata['a2a.sink_exception_class'] ?? '');
    }

    #[Test]
    public function transportFailureClassificationRetainedForExistingCategories(): void
    {
        // Idle/connection/timeout categories still flow through unchanged.
        $transport = new FakeStreamingTransport([FakeTransportException::timedOut()]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_TIMEOUT,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function overallDeadlineExpiryIsClassifiedAsTimeoutNotConnection(): void
    {
        // StreamTransportException with CATEGORY_OVERALL_DEADLINE must be
        // classified as TRANSPORT_TIMEOUT, not TRANSPORT_CONNECTION.
        $transport = new FakeStreamingTransport([
            new StreamTransportException(
                'Streaming response exceeded its overall time budget.',
                StreamTransportException::CATEGORY_OVERALL_DEADLINE,
            ),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_TIMEOUT,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function idleReadTimeoutIsClassifiedAsTimeout(): void
    {
        // StreamTransportException with CATEGORY_IDLE_READ must also be
        // classified as TRANSPORT_TIMEOUT.
        $transport = new FakeStreamingTransport([
            new StreamTransportException(
                'Streaming read failed: ...',
                StreamTransportException::CATEGORY_IDLE_READ,
            ),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_TIMEOUT,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function streamTransportExceptionWithoutCategoryDefaultsToConnection(): void
    {
        // Backward compatibility: a StreamTransportException with the
        // default CATEGORY_CONNECTION is classified as connection.
        $transport = new FakeStreamingTransport([
            new StreamTransportException('connection lost'),
        ]);

        $result = self::jsonRpcClient($transport)->streamMessage(self::request(), new CollectingSink());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_CONNECTION,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }
}
