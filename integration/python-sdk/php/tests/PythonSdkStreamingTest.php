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
use GuzzleHttp\Client as GuzzleClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function microtime;

/**
 * Part 6: A2A Forge streaming client interoperability against the official
 * A2A Python SDK server (v1.4.1) over real loopback HTTP using the JSON-RPC
 * streaming binding (SendStreamingMessage / SubscribeToTask).
 *
 * The Python SDK server must be running on http://127.0.0.1:8099 before
 * these tests execute (see scripts/start-python-server.sh).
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
     * @return array{state: string, taskId: string, text: string, metadata: array<string, mixed>}
     */
    private function sinkResult(ExecutionRequest $request, float $maxSeconds = 10.0): array
    {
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

        $result = $this->streamingClient()->streamMessage($request, $sink);

        return [
            'state'   => $result->state->value,
            'taskId'  => $result->taskId,
            'text'    => $result->text(),
            'metadata'=> $result->metadata,
            'events'  => count($sink->events),
        ];
    }

    #[Test]
    public function streamingSendMessageReturnsEventsAndCompletedTask(): void
    {
        $collected = $this->sinkResult(
            new ExecutionRequest(A2aMessage::text('hello streaming', 'ctx-stream-1', 'msg-stream-1')),
        );

        self::assertSame(A2aTaskState::Completed->value, $collected['state'], $collected['text']);
        self::assertGreaterThan(0, $collected['events'], 'Expected at least one streaming event');
        self::assertNotSame('', $collected['taskId']);
        self::assertStringContainsString('hello streaming', $collected['text']);
    }

    #[Test]
    public function streamingWithDelayTakesTime(): void
    {
        $start = microtime(true);

        $collected = $this->sinkResult(
            new ExecutionRequest(A2aMessage::text('delay 1 research', 'ctx-stream-delay', 'msg-stream-delay')),
            30.0,
        );

        $elapsed = microtime(true) - $start;

        self::assertSame(A2aTaskState::Completed->value, $collected['state']);
        self::assertGreaterThanOrEqual(0.8, $elapsed, 'Expected streaming to take at least 0.8s');
        self::assertStringContainsString('delay 1 research', $collected['text']);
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
        $hasTransportError = array_key_exists(JsonRpcA2aClient::META_TRANSPORT_ERROR, $result->metadata);
        self::assertFalse(
            $hasTransportError,
            'Crash must be a protocol failure, not a transport failure.'
        );
    }
}
