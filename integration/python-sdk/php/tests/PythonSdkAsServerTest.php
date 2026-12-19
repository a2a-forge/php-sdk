<?php

declare(strict_types=1);

namespace A2aForge\Interop\Tests;

use A2aForge\Client\Http\BoundedHttpClientInterface;
use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Protocol\AgentCardDiscovery;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionRequest;
use GuzzleHttp\Client as GuzzleClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function microtime;
use function sprintf;
use function usleep;

use const JSON_THROW_ON_ERROR;

/**
 * Part 4: A2A Forge client interoperability against the official A2A Python
 * SDK server (v1.4.1) over real loopback HTTP using the JSON-RPC binding.
 *
 * The Python SDK server must be running on http://127.0.0.1:8099 before
 * these tests execute (see scripts/start-python-server.sh).
 */
final class PythonSdkAsServerTest extends TestCase
{
    private const PYTHON_BASE = 'http://127.0.0.1:8099';

    private function clientConfig(array $overrides = []): ClientConfig
    {
        return ClientConfig::fromArray(array_merge([
            'endpoint' => self::PYTHON_BASE . '/a2a',
            'transport_timeout_seconds' => 10,
            'poll_interval_ms' => 100,
        ], $overrides));
    }

    private function boundedHttp(): BoundedHttpClientInterface
    {
        $bounded = GuzzleBoundedHttpClient::wrap(new GuzzleClient());

        if ($bounded === null) {
            throw new RuntimeException('Guzzle client must be bounded-wrappable.');
        }

        return $bounded;
    }

    private function client(): JsonRpcA2aClient
    {
        return new JsonRpcA2aClient(
            $this->clientConfig(),
            $this->boundedHttp(),
            new RequestFactory(),
            new StreamFactory(),
        );
    }

    private function discovery(): AgentCardDiscovery
    {
        return new AgentCardDiscovery($this->boundedHttp(), new RequestFactory());
    }

    #[Test]
    public function discoveryReturnsForgeCompatibleCard(): void
    {
        $card = $this->discovery()->fetch($this->clientConfig());

        self::assertSame('Python SDK Test Agent', $card->name);
        self::assertSame('1.0.0', $card->version);
        self::assertNotEmpty($card->supportedInterfaces);

        $jsonRpc = array_filter(
            $card->supportedInterfaces,
            fn ($i) => $i['protocolBinding'] === 'JSONRPC'
        );
        self::assertNotEmpty($jsonRpc, 'Agent card must advertise a JSON-RPC interface');
    }

    #[Test]
    public function blockingSendMessageReturnsCompletedTask(): void
    {
        $client = $this->client();

        $result = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('hello from forge', 'ctx-block')),
        );

        self::assertSame(A2aTaskState::Completed, $result->state, $result->text());
        self::assertStringContainsString(
            'Python SDK server echo:',
            $result->artifacts[0]['parts'][0]['text'] ?? '',
        );
        self::assertNotSame('', $result->taskId);
    }

    #[Test]
    public function asyncSubmitPollAndCompletion(): void
    {
        $client = $this->client();

        $request = new ExecutionRequest(A2aMessage::text('delay 2 research', 'ctx-async', 'msg-async-1'));

        $submitted = $client->submitTask($request);

        self::assertSame(A2aTaskState::Submitted, $submitted->state);
        self::assertNotSame('', $submitted->taskId);

        $final = $client->waitForTask($submitted->taskId, 'ctx-async', 20.0, 100);

        self::assertSame(A2aTaskState::Completed, $final->state);
        self::assertStringContainsString('delay 2 research', $final->text());
    }

    #[Test]
    public function cancelHoldTask(): void
    {
        $client = $this->client();

        $submitted = $client->submitTask(
            new ExecutionRequest(A2aMessage::text('hold research', 'ctx-hold')),
        );

        self::assertSame(A2aTaskState::Submitted, $submitted->state);

        // Wait for WORKING state before canceling
        $deadline = microtime(true) + 10.0;
        $polled = null;
        do {
            $polled = $client->getTask($submitted->taskId, 'ctx-hold');
            usleep(100_000);
        } while ($polled->state !== A2aTaskState::Working && microtime(true) < $deadline);

        self::assertSame(A2aTaskState::Working, $polled->state);

        $canceled = $client->cancelTask($submitted->taskId, 'ctx-hold');

        self::assertSame(A2aTaskState::Canceled, $canceled->state);
    }

    #[Test]
    public function cancelCompletedTaskIsRejected(): void
    {
        $client = $this->client();

        $completed = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('research quick', 'ctx-done')),
        );

        self::assertSame(A2aTaskState::Completed, $completed->state);

        $cancel = $client->cancelTask($completed->taskId, 'ctx-done');

        self::assertSame(A2aTaskState::Failed, $cancel->state);
        self::assertSame(
            -32002,
            $cancel->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE] ?? null,
        );
        self::assertSame(
            'TASK_NOT_CANCELABLE',
            $cancel->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON] ?? null,
        );
    }

    #[Test]
    public function executorCrashIsProtocolFailureNotTransportFailure(): void
    {
        $client = $this->client();

        $result = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('crash now', 'ctx-crash')),
        );

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertFalse(isset($result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR]));
    }

    #[Test]
    public function unknownTaskReturnsFailed(): void
    {
        $client = $this->client();

        $result = $client->getTask('nonexistent-task-12345', 'ctx-fake');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            -32001,
            $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE] ?? null,
        );
        self::assertSame(
            'TASK_NOT_FOUND',
            $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON] ?? null,
        );
    }

    #[Test]
    public function shortBudgetReturnsStillRunningThenCollects(): void
    {
        $client = $this->client(
            $this->clientConfig(['transport_timeout_seconds' => 30])
        );

        $early = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('delay 5 research', 'ctx-budget')),
            0.5,
        );

        self::assertFalse($early->isTerminal());
        self::assertTrue($early->metadata[JsonRpcA2aClient::META_STILL_RUNNING] ?? false);
        self::assertNotSame('', $early->taskId);

        $final = $client->waitForTask($early->taskId, 'ctx-budget', 20.0, 100);

        self::assertSame(A2aTaskState::Completed, $final->state);
        self::assertStringContainsString('delay 5 research', $final->text());
    }
}
