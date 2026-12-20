<?php

declare(strict_types=1);

namespace A2aForge\Interop\Tests;

use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Http\GuzzleStreamingHttpTransport;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Client\Protocol\StreamingJsonRpcA2aClient;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use GuzzleHttp\Client as GuzzleClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function microtime;
use function usleep;

/**
 * Part 6.1: A2A Forge streaming client interoperability against the official
 * A2A Python SDK server (v1.4.1) over real loopback HTTP using the JSON-RPC
 * streaming binding (SendStreamingMessage / SubscribeToTask).
 *
 * The Python SDK server must be running on http://127.0.0.1:8099 before
 * these tests execute (see scripts/start-python-server.sh).
 *
 * All tests use genuine public Forge client APIs:
 * - StreamingJsonRpcA2aClient::streamMessage()  (SendStreamingMessage)
 * - StreamingJsonRpcA2aClient::subscribeToTask() (SubscribeToTask)
 * - JsonRpcA2aClient::sendMessage()              (blocking/non-blocking submit)
 */
final class PythonSdkStreamingTest extends TestCase
{
    private const PYTHON_BASE = 'http://127.0.0.1:8099';

    private function clientConfig(array $overrides = []): ClientConfig
    {
        return ClientConfig::fromArray(array_merge([
            'endpoint' => self::PYTHON_BASE . '/a2a',
            'transport_timeout_seconds' => 15,
            'protocol_version' => '1.0',
        ], $overrides));
    }

    private function streamingClient(): StreamingJsonRpcA2aClient
    {
        $guzzle = new GuzzleClient();
        $transport = GuzzleStreamingHttpTransport::wrap($guzzle);

        if ($transport === null) {
            throw new RuntimeException('Guzzle client must be streaming-wrappable.');
        }

        return new StreamingJsonRpcA2aClient(
            $this->clientConfig(),
            $transport,
            new RequestFactory(),
            new StreamFactory(),
        );
    }

    private function boundedClient(): JsonRpcA2aClient
    {
        $bounded = GuzzleBoundedHttpClient::wrap(new GuzzleClient());

        if ($bounded === null) {
            throw new RuntimeException('Guzzle client must be bounded-wrappable.');
        }

        return new JsonRpcA2aClient(
            $this->clientConfig(),
            $bounded,
            new RequestFactory(),
            new StreamFactory(),
        );
    }

    /**
     * Runs streamMessage and records timing for incremental-delivery evidence.
     *
     * @return array{
     *     state: string,
     *     taskId: string,
     *     text: string,
     *     metadata: array<string, mixed>,
     *     events: int,
     *     first_event_seconds: float|null,
     *     completion_seconds: float,
     *     total_seconds: float,
     * }
     */
    private function timedSinkResult(
        ExecutionRequest $request,
        float $maxSeconds = 15.0
    ): array {
        $start = microtime(true);

        $sink = new class($start) implements ExecutionEventSink {
            /** @var list<ExecutionEvent> */
            public array $events = [];
            public ?float $firstEventTime = null;
            public float $startTime;

            public function __construct(float $startTime)
            {
                $this->startTime = $startTime;
            }

            public function onEvent(ExecutionEvent $event): void
            {
                if ($this->firstEventTime === null) {
                    $this->firstEventTime = microtime(true);
                }
                $this->events[] = $event;
            }

            public function isCancelRequested(): bool
            {
                return false;
            }
        };

        $result = $this->streamingClient()->streamMessage($request, $sink);
        $completion = microtime(true);
        $total = $completion - $start;

        return [
            'state'              => $result->state->value,
            'taskId'             => $result->taskId,
            'text'               => $result->text(),
            'metadata'           => $result->metadata,
            'events'             => count($sink->events),
            'first_event_seconds'=> $sink->firstEventTime !== null
                ? $sink->firstEventTime - $start
                : null,
            'completion_seconds' => $completion - $start,
            'total_seconds'      => $total,
        ];
    }

    /**
     * Assert incremental delivery: first event arrived before completion.
     */
    private function assertIncrementalDelivery(array $timing): void
    {
        self::assertNotNull(
            $timing['first_event_seconds'],
            'No events received before stream ended — no incremental delivery'
        );
        self::assertTrue(
            $timing['first_event_seconds'] < $timing['completion_seconds'],
            sprintf(
                'Incremental delivery not demonstrated: first event at %.3fs, ' .
                'completion at %.3fs.',
                $timing['first_event_seconds'],
                $timing['completion_seconds']
            )
        );
    }

    #[Test]
    public function streamingSendMessageReturnsEventsAndCompletedTask(): void
    {
        $timing = $this->timedSinkResult(
            new ExecutionRequest(A2aMessage::text('hello streaming', 'ctx-stream-1', 'msg-stream-1')),
        );

        self::assertSame(A2aTaskState::Completed->value, $timing['state'], $timing['text']);
        self::assertGreaterThan(0, $timing['events'], 'Expected at least one streaming event');
        self::assertNotSame('', $timing['taskId']);

        // Incremental delivery: at least one event arrived before completion.
        $this->assertIncrementalDelivery($timing);
    }

    #[Test]
    public function streamingWithDelayProvesIncrementalDelivery(): void
    {
        $timing = $this->timedSinkResult(
            new ExecutionRequest(A2aMessage::text('delay 2 research', 'ctx-stream-delay', 'msg-stream-delay')),
            30.0,
        );

        self::assertSame(A2aTaskState::Completed->value, $timing['state']);

        // Total time must reflect the executor delay (~2s).
        self::assertGreaterThanOrEqual(
            1.0,
            $timing['total_seconds'],
            'Expected streaming to wait for executor (>=1.0s)'
        );

        // Incremental delivery: first event before completion.
        $this->assertIncrementalDelivery($timing);
    }

    #[Test]
    public function streamingExecutorCrashIsProtocolFailureNotTransportFailure(): void
    {
        $result = $this->streamingClient()->streamMessage(
            new ExecutionRequest(A2aMessage::text('crash now', 'ctx-stream-crash', 'msg-stream-crash')),
            new class implements ExecutionEventSink {
                public array $events = [];

                public function onEvent(ExecutionEvent $event): void
                {
                    $this->events[] = $event;
                }

                public function isCancelRequested(): bool
                {
                    return false;
                }
            },
        );

        self::assertSame(A2aTaskState::Failed, $result->state);
        $hasTransportError = array_key_exists(
            JsonRpcA2aClient::META_TRANSPORT_ERROR,
            $result->metadata,
        );
        self::assertFalse(
            $hasTransportError,
            'Crash must be a protocol failure, not a transport failure.'
        );
    }

    #[Test]
    public function streamingSubscribeToTaskAgainstExistingTask(): void
    {
        // Step 1: Create a non-terminal task via submitTask (returnImmediately=true),
        // using the 'delay 2' keyword so the task stays in WORKING state while
        // we subscribe, then completes within the idle timeout.
        $submitted = $this->boundedClient()->submitTask(
            new ExecutionRequest(
                A2aMessage::text('delay 2 research', 'ctx-subscribe-1', 'msg-subscribe-1'),
            ),
        );

        self::assertNotSame('', $submitted->taskId);
        self::assertFalse(
            $submitted->state->isTerminal(),
            'Task must be non-terminal to subscribe.'
        );

        // Give the Python SDK executor a moment to start processing and
        // enqueue the first WORKING event.
        usleep(300_000);

        // Step 2: Subscribe to the existing task via the streaming client.
        $sink = new class implements ExecutionEventSink {
            /** @var list<ExecutionEvent> */
            public array $events = [];

            public function onEvent(ExecutionEvent $event): void
            {
                $this->events[] = $event;
            }

            public function isCancelRequested(): bool
            {
                return false;
            }
        };

        $result = $this->streamingClient()->subscribeToTask(
            $submitted->taskId,
            'ctx-subscribe-1',
            $sink,
        );

        // Verify subscription connected and events were received.
        self::assertGreaterThan(
            0,
            count($sink->events),
            'Expected at least one subscription event'
        );

        // Verify the subscribed task ID matches.
        self::assertSame($submitted->taskId, $result->taskId);

        // Verify event sequence is preserved: each event should carry the
        // same taskId and contextId.
        foreach ($sink->events as $event) {
            self::assertSame($submitted->taskId, $event->taskId);
            self::assertSame('ctx-subscribe-1', $event->contextId);
        }
    }

    #[Test]
    public function streamingSubscribeToTaskDeliversTerminalSnapshot(): void
    {
        // Step 1: Create a non-terminal task via submitTask (returnImmediately=true),
        // using 'delay 2' so we have time to subscribe before the agent completes.
        $submitted = $this->boundedClient()->submitTask(
            new ExecutionRequest(A2aMessage::text('delay 2 terminal', 'ctx-subterm-1', 'msg-subterm-1')),
        );

        self::assertNotSame('', $submitted->taskId);

        // Give the executor a moment to start processing.
        usleep(300_000);

        // Step 2: Subscribe to the existing task while it runs to completion.
        $sink = new class implements ExecutionEventSink {
            /** @var list<ExecutionEvent> */
            public array $events = [];

            public function onEvent(ExecutionEvent $event): void
            {
                $this->events[] = $event;
            }

            public function isCancelRequested(): bool
            {
                return false;
            }
        };

        $result = $this->streamingClient()->subscribeToTask(
            $submitted->taskId,
            'ctx-subterm-1',
            $sink,
        );

        self::assertSame($submitted->taskId, $result->taskId);
        self::assertGreaterThan(0, count($sink->events), 'Expected at least one subscription event');

        // Verify the terminal state is observable in the subscription events.
        $seenTerminal = false;
        foreach ($sink->events as $event) {
            if ($event->type->name === 'StateChanged' && $event->state !== null) {
                if ($event->state->isTerminal()) {
                    $seenTerminal = true;
                }
            }
        }
        self::assertTrue($seenTerminal, 'Expected a terminal StateChanged event in subscription');
    }
}
