<?php

declare(strict_types=1);

namespace A2aForge\Harness\Tests;

use A2aForge\Client\Http\BoundedHttpClientInterface;
use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Protocol\AgentCardDiscovery;
use A2aForge\Client\Protocol\AgentCardDiscoveryException;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Harness\Tests\Support\Processes;
use GuzzleHttp\Client as GuzzleClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function file_get_contents;
use function json_decode;
use function microtime;
use function sprintf;
use function stream_context_create;
use function usleep;

use const JSON_THROW_ON_ERROR;

/**
 * E6.5 live interoperability proof: two independent PHP agent processes
 * (researcher + coordinator) communicating over real loopback HTTP via
 * the extracted mezzio server handlers, SQLite store, TaskWorker and the
 * native protocol client. No Mona classes, no in-process shortcuts: every
 * scenario crosses a socket between separate processes with separate
 * databases.
 */
final class TwoAgentInteropTest extends TestCase
{
    private Processes $processes;

    protected function setUp(): void
    {
        $this->processes = new Processes();
    }

    protected function tearDown(): void
    {
        $this->processes->stopAll();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function clientConfig(string $endpoint, array $overrides = []): ClientConfig
    {
        return ClientConfig::fromArray(array_merge([
            'endpoint' => $endpoint,
            'transport_timeout_seconds' => 10,
            'poll_interval_ms' => 100,
        ], $overrides));
    }

    private function boundedHttp(int $maxResponseBytes = GuzzleBoundedHttpClient::DEFAULT_MAX_RESPONSE_BYTES): BoundedHttpClientInterface
    {
        $bounded = GuzzleBoundedHttpClient::wrap(new GuzzleClient(), $maxResponseBytes);

        if ($bounded === null) {
            throw new RuntimeException('Guzzle client must be bounded-wrappable.');
        }

        return $bounded;
    }

    private function client(ClientConfig $config, ?BoundedHttpClientInterface $http = null): JsonRpcA2aClient
    {
        return new JsonRpcA2aClient($config, $http ?? $this->boundedHttp(), new RequestFactory(), new StreamFactory());
    }

    private function discovery(ClientConfig $config, ?BoundedHttpClientInterface $http = null): AgentCardDiscovery
    {
        return new AgentCardDiscovery($http ?? $this->boundedHttp(), new RequestFactory());
    }

    /**
     * @param array<string, string> $agentEnv
     *
     * @return array{port: int, url: string, db: string}
     */
    private function startResearcher(array $agentEnv = [], bool $withWorker = false, ?string $db = null, ?int $port = null): array
    {
        $agent = $this->processes->startAgent('researcher', $port, $db, $agentEnv);
        $this->processes->waitForHttp(
            $agent['url'] . ($agentEnv['A2A_HARNESS_DISCOVERY_PATH'] ?? '/.well-known/agent-card.json'),
        );

        if ($withWorker) {
            $this->processes->startWorker('researcher', $agent['db'], $agentEnv);
            usleep(300_000);
        }

        return $agent;
    }

    /**
     * @param array{port: int, url: string, db: string} $researcher
     * @param array<string, string>                       $researcherEnv
     *
     * @return array{port: int, url: string, db: string}
     */
    private function startCoordinator(array $researcher, array $researcherEnv = [], bool $withWorker = false): array
    {
        $env = array_merge([
            'A2A_HARNESS_RESEARCHER_ENDPOINT' => $researcher['url'] . '/a2a',
        ], $researcherEnv);

        $agent = $this->processes->startAgent('coordinator', null, null, $env);
        $this->processes->waitForHttp($agent['url'] . '/.well-known/agent-card.json');

        if ($withWorker) {
            $this->processes->startWorker('coordinator', $agent['db'], $env);
            usleep(300_000);
        }

        return $agent;
    }

    #[Test]
    public function discoveryWorksAtCustomPathAndFailsLoudlyAtWrongPath(): void
    {
        $researcher = $this->startResearcher([
            'A2A_HARNESS_DISCOVERY_PATH' => '/.well-known/agents/researcher',
        ]);

        $config = $this->clientConfig($researcher['url'] . '/a2a', [
            'discovery_path' => '/.well-known/agents/researcher',
        ]);

        $card = $this->discovery($config)->fetch($config);

        self::assertSame('researcher', $card->name);
        self::assertSame('JSONRPC', $card->supportedInterfaces[0]['protocolBinding']);

        $defaultPathConfig = $this->clientConfig($researcher['url'] . '/a2a');

        try {
            $this->discovery($defaultPathConfig)->fetch($defaultPathConfig);
            self::fail('Expected AgentCardDiscoveryException for the default path.');
        } catch (AgentCardDiscoveryException $e) {
            self::assertStringContainsString('404', $e->getMessage());
        }
    }

    #[Test]
    public function blockingExecutionReturnsResearcherAnswer(): void
    {
        $researcher = $this->startResearcher();
        $client     = $this->client($this->clientConfig($researcher['url'] . '/a2a'));

        $result = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('research fragmentation', 'ctx-block')),
        );

        self::assertSame(A2aTaskState::Completed, $result->state, $result->text());
        self::assertStringContainsString('research: research fragmentation', $result->text());
        self::assertNotSame('', $result->taskId);
    }

    #[Test]
    public function asyncSubmitPollAndIdempotentDuplicate(): void
    {
        $researcher = $this->startResearcher(withWorker: true);
        $client     = $this->client($this->clientConfig($researcher['url'] . '/a2a'));

        $request = new ExecutionRequest(A2aMessage::text('delay research ports', 'ctx-async', 'msg-dup-1'));

        $first  = $client->submitTask($request);
        $second = $client->submitTask($request, 'msg-dup-1');

        self::assertSame(A2aTaskState::Submitted, $first->state);
        self::assertSame($first->taskId, $second->taskId, 'Duplicate submit with same messageId must return the same task.');

        $final = $client->waitForTask($first->taskId, 'ctx-async', 20.0, 100);

        self::assertSame(A2aTaskState::Completed, $final->state);
        self::assertStringContainsString('research: delay research ports', $final->text());
    }

    #[Test]
    public function submittedTaskSurvivesResearcherServerRestart(): void
    {
        $researcher = $this->startResearcher();
        $client     = $this->client($this->clientConfig($researcher['url'] . '/a2a'));

        $submitted = $client->submitTask(
            new ExecutionRequest(A2aMessage::text('research persistence', 'ctx-persist')),
        );

        self::assertSame(A2aTaskState::Submitted, $submitted->state);

        // Restart the server process on the same port + database, then run
        // a worker: the pre-restart submission must still complete.
        $this->processes->stopAll();
        $this->processes = new Processes();

        $restarted = $this->startResearcher(db: $researcher['db'], port: $researcher['port'], withWorker: true);
        self::assertSame($researcher['url'], $restarted['url']);

        $final = $client->waitForTask($submitted->taskId, 'ctx-persist', 20.0, 100);

        self::assertSame(A2aTaskState::Completed, $final->state);
        self::assertStringContainsString('research persistence', $final->text());
    }

    #[Test]
    public function activeTaskCanBeCanceledThroughTheWorker(): void
    {
        $researcher = $this->startResearcher(withWorker: true);
        $client     = $this->client($this->clientConfig($researcher['url'] . '/a2a'));

        $submitted = $client->submitTask(
            new ExecutionRequest(A2aMessage::text('hold research', 'ctx-cancel')),
        );

        $deadline = microtime(true) + 10.0;

        do {
            $polled = $client->getTask($submitted->taskId, 'ctx-cancel');
            usleep(100_000);
        } while ($polled->state !== A2aTaskState::Working && microtime(true) < $deadline);

        self::assertSame(A2aTaskState::Working, $polled->state);

        $client->cancelTask($submitted->taskId, 'ctx-cancel');

        $final = $client->waitForTask($submitted->taskId, 'ctx-cancel', 15.0, 100);

        self::assertSame(A2aTaskState::Canceled, $final->state);
    }

    #[Test]
    public function cancelingCompletedTaskIsRejectedWithReason(): void
    {
        $researcher = $this->startResearcher();
        $client     = $this->client($this->clientConfig($researcher['url'] . '/a2a'));

        $completed = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('research quick', 'ctx-done')),
        );
        self::assertSame(A2aTaskState::Completed, $completed->state);

        $cancel = $client->cancelTask($completed->taskId, 'ctx-done');

        self::assertSame(A2aTaskState::Failed, $cancel->state);
        self::assertSame(
            'TASK_NOT_CANCELABLE',
            $cancel->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON] ?? null,
        );
    }

    #[Test]
    public function shortBudgetReturnsStillRunningThenCollectsResult(): void
    {
        $researcher = $this->startResearcher(withWorker: true);
        $client     = $this->client($this->clientConfig($researcher['url'] . '/a2a'));

        $early = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('delay research timelines', 'ctx-budget')),
            0.4,
        );

        self::assertFalse($early->isTerminal());
        self::assertTrue($early->metadata[JsonRpcA2aClient::META_STILL_RUNNING] ?? false);
        self::assertNotSame('', $early->taskId);

        $final = $client->waitForTask($early->taskId, 'ctx-budget', 20.0, 100);

        self::assertSame(A2aTaskState::Completed, $final->state);
        self::assertStringContainsString('delay research timelines', $final->text());
    }

    #[Test]
    public function coordinatorDelegatesToResearcherOverHttp(): void
    {
        $researcher  = $this->startResearcher(withWorker: true);
        $coordinator = $this->startCoordinator($researcher);
        $client      = $this->client($this->clientConfig($coordinator['url'] . '/a2a', [
            'transport_timeout_seconds' => 30,
        ]));

        $result = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('delegate: research fragmentation', 'ctx-delegate')),
        );

        self::assertSame(A2aTaskState::Completed, $result->state, $result->text());
        self::assertStringContainsString('coordinator via researcher:', $result->text());
        self::assertStringContainsString('research: research fragmentation', $result->text());
    }

    #[Test]
    public function coordinatorPropagatesPeerUnavailableAsTaskFailure(): void
    {
        $deadPort = Processes::freePort();
        $env      = [
            'A2A_HARNESS_RESEARCHER_ENDPOINT' => 'http://127.0.0.1:' . $deadPort . '/a2a',
        ];

        $coordinator = $this->processes->startAgent('coordinator', null, null, $env);
        $this->processes->waitForHttp($coordinator['url'] . '/.well-known/agent-card.json');

        $client = $this->client($this->clientConfig($coordinator['url'] . '/a2a', [
            'transport_timeout_seconds' => 30,
        ]));

        $result = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('delegate: research anything', 'ctx-dead')),
        );

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertStringContainsString('researcher', $result->text());
        // The coordinator answered with a protocol failure, not a
        // transport failure of its own: the client transport was fine.
        self::assertFalse(isset($result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR]));
    }

    #[Test]
    public function executorCrashIsProtocolFailureNotTransportFailure(): void
    {
        $researcher = $this->startResearcher();
        $client     = $this->client($this->clientConfig($researcher['url'] . '/a2a'));

        $result = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('crash now', 'ctx-crash')),
        );

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertFalse(isset($result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR]));
    }

    #[Test]
    public function peerUnavailableIsConnectionTransportFailure(): void
    {
        $deadPort = Processes::freePort();
        $client   = $this->client($this->clientConfig('http://127.0.0.1:' . $deadPort . '/a2a'));

        $result = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text('research anything', 'ctx-nowhere')),
        );

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_CONNECTION,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] ?? null,
        );
    }

    #[Test]
    public function unknownRemoteStateIsLossyFailedWithRawPreserved(): void
    {
        $fake   = $this->processes->startFakePeer('unknown-state');
        $client = $this->client($this->clientConfig($fake['url'] . '/a2a'));

        $result = $client->getTask('fake-task-1', 'ctx-fake');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertTrue($result->metadata[JsonRpcA2aClient::META_STATE_UNMAPPED] ?? false);
        self::assertSame(
            'TASK_STATE_FUTURE',
            $result->metadata[JsonRpcA2aClient::META_REMOTE_STATE_RAW] ?? null,
        );
    }

    #[Test]
    public function oversizedResponseIsRejectedByTransportLimit(): void
    {
        $fake   = $this->processes->startFakePeer('big');
        $client = $this->client(
            $this->clientConfig($fake['url'] . '/a2a'),
            $this->boundedHttp(1024),
        );

        $result = $client->getTask('fake-task-1', 'ctx-fake');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_RESPONSE_TOO_LARGE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR] ?? null,
        );
    }

    #[Test]
    public function invalidCardFailsDiscoveryLoudly(): void
    {
        $fake   = $this->processes->startFakePeer('invalid-card');
        $config = $this->clientConfig($fake['url'] . '/a2a');

        $this->expectException(AgentCardDiscoveryException::class);

        $this->discovery($config)->fetch($config);
    }

    #[Test]
    public function restBindingAnswersTaskQueriesOnSameServer(): void
    {
        $researcher = $this->startResearcher();

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'timeout' => 10,
                'ignore_errors' => true,
                'header' => "Content-Type: application/a2a+json\r\nA2A-Version: 1.0\r\n",
                'content' => sprintf(
                    '{"message":{"messageId":"rest-1","contextId":"ctx-rest","role":"ROLE_USER","parts":[{"text":"research rest"}]},"configuration":{"returnImmediately":true}}',
                ),
            ],
        ]);

        $body = file_get_contents($researcher['url'] . '/a2a/message:send', false, $context);

        self::assertNotFalse($body);

        /** @var array<string, mixed> $task */
        $task = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('TASK_STATE_SUBMITTED', $task['task']['status']['state']);
        self::assertNotSame('', $task['task']['id']);
    }
}
