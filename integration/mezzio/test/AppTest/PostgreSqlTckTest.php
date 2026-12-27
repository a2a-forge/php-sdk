<?php

declare(strict_types=1);

namespace AppTest;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\Handler\RestHandler;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Mezzio\Tests\Support\Requests;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use A2aForge\Mezzio\Tests\Support\SynchronousStreamingDriver;
use A2aForge\Mezzio\VersionNegotiator;
use A2aForge\Storage\PostgreSql\PostgreSqlTaskStore;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_map;
use function array_merge;
use function getenv;
use function sprintf;

/**
 * TCK (Binding Equivalence + Streaming) run against PostgreSqlTaskStore.
 *
 * Mirrors {@see \A2aForge\Mezzio\Tests\Handler\BindingEquivalenceTest} and
 * {@see \A2aForge\Mezzio\Tests\Stream\TaskStreamingLifecycleTest} but uses
 * {@see PostgreSqlTaskStore} instead of {@see InMemoryTaskStore}, validating
 * that the JSON-RPC and HTTP+JSON handlers behave identically when backed
 * by PostgreSQL.
 *
 * Requires a running PostgreSQL instance.
 */
final class PostgreSqlTckTest extends TestCase
{
    private PostgreSqlTaskStore $tasks;
    private ScriptedExecutor $executor;

    protected function setUp(): void
    {
        $dsn = [
            'host'     => getenv('A2A_PG_HOST') ?: 'localhost',
            'port'     => getenv('A2A_PG_PORT') ?: '5433',
            'dbname'   => getenv('A2A_PG_DBNAME') ?: 'a2a_forge_tck',
            'user'     => getenv('A2A_PG_USER') ?: 'postgres',
            'password' => getenv('A2A_PG_PASSWORD') ?: 'postgres',
        ];

        $this->tasks    = new PostgreSqlTaskStore($dsn);
        $this->executor = ScriptedExecutor::ok();

        // Clean schema for a deterministic run.
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $dsn['host'], $dsn['port'], $dsn['dbname']),
            $dsn['user'],
            $dsn['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec('DROP TABLE IF EXISTS a2a_task_events CASCADE');
        $pdo->exec('DROP TABLE IF EXISTS a2a_tasks CASCADE');
        unset($pdo);

        // Re-apply migration on clean schema.
        $this->tasks = new PostgreSqlTaskStore($dsn);
    }

    private function jsonRpcHandler(): JsonRpcHandler
    {
        $service = new TaskExecutionService($this->executor, $this->tasks, null, 'tck-agent');
        return new JsonRpcHandler(
            $service,
            $this->tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
            new StreamFrameTranslator(),
            null,
            new SynchronousStreamingDriver(),
            1,
        );
    }

    private function restHandler(): RestHandler
    {
        $service = new TaskExecutionService($this->executor, $this->tasks, null, 'tck-agent');
        return new RestHandler(
            $service,
            $this->tasks,
            new A2aObjectFactory(),
            new VersionNegotiator(),
            new ErrorResponseFactory(),
            new ResponseFactory(),
            new StreamFactory(),
            A2aProtocol::BASE_PATH,
            new StreamFrameTranslator(),
            null,
            new SynchronousStreamingDriver(),
            1,
        );
    }

    private function sendMessageParams(string $text): array
    {
        return [
            'message' => [
                'role'  => 'ROLE_USER',
                'parts' => [['text' => $text]],
            ],
        ];
    }

    #[Test]
    public function bothBindingsSupportSendMessage(): void
    {
        $jrParams = array_merge(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage'], ['params' => $this->sendMessageParams('hi')]);
        $jr       = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json($jrParams)));
        $rr       = $this->restHandler()->handle(Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json($this->sendMessageParams('hi'))));

        self::assertSame(200, $jr->getStatusCode());
        self::assertSame(200, $rr->getStatusCode());
        $jb = Requests::body($jr);
        $rb = Requests::body($rr);
        self::assertArrayHasKey('message', $jb['result']);
        self::assertArrayHasKey('message', $rb);
        self::assertSame('answer: hi', $jb['result']['message']['parts'][0]['text']);
        self::assertSame('answer: hi', $rb['message']['parts'][0]['text']);
    }

    #[Test]
    public function bothBindingsReturnTaskNotFoundForMissingTask(): void
    {
        $jr = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'GetTask',
            'params'  => ['id' => 'nonexistent'],
        ])));
        $rr = $this->restHandler()->handle(Requests::rest('GET', A2aProtocol::BASE_PATH . '/tasks/nonexistent'));
        $jb = Requests::body($jr);
        $rb = Requests::body($rr);
        self::assertSame(-32001, $jb['error']['code']);
        self::assertSame('TASK_NOT_FOUND', $jb['error']['data'][0]['reason']);
        self::assertSame(404, $rr->getStatusCode());
        self::assertSame('TASK_NOT_FOUND', $rb['error']['details'][0]['reason']);
    }

    #[Test]
    public function bothBindingsRejectUnsupportedVersion(): void
    {
        $jr = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'SendMessage',
            'params'  => $this->sendMessageParams('hi'),
        ]), '0.9'));
        $rr = $this->restHandler()->handle(Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json($this->sendMessageParams('hi')), '0.9'));
        $jb = Requests::body($jr);
        $rb = Requests::body($rr);
        self::assertSame(-32009, $jb['error']['code']);
        self::assertSame('VERSION_NOT_SUPPORTED', $rb['error']['details'][0]['reason']);
    }

    #[Test]
    public function streamingFrameSequencesAreEquivalentAcrossBindings(): void
    {
        [$jsonRpc] = $this->handlers();
        [, $rest]  = $this->handlers();

        $jsonRpcParams   = array_merge(['jsonrpc' => '2.0', 'id' => 'pg-parity-1', 'method' => 'SendStreamingMessage'], ['params' => $this->sendMessageParams('hi')]);
        $jsonRpcResponse = $jsonRpc->handle(Requests::jsonRpc(Requests::json($jsonRpcParams)));

        $restResponse = $rest->handle(Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_STREAM, Requests::json($this->sendMessageParams('hi'))));

        self::assertSame(200, $jsonRpcResponse->getStatusCode());
        self::assertSame(200, $restResponse->getStatusCode());
        self::assertSame('text/event-stream', $jsonRpcResponse->getHeaderLine('Content-Type'));
        self::assertSame('text/event-stream', $restResponse->getHeaderLine('Content-Type'));

        $jsonRpcEnvelopes = Requests::sseFrames($jsonRpcResponse);
        $jsonRpcFrames    = array_map(
            static fn (array $envelope): array => $envelope['result'],
            $jsonRpcEnvelopes,
        );
        foreach ($jsonRpcEnvelopes as $envelope) {
            self::assertSame('pg-parity-1', $envelope['id']);
            self::assertArrayNotHasKey('stream', $envelope['result']);
        }

        $restFrames = Requests::sseFrames($restResponse);

        self::assertCount(4, $jsonRpcFrames);
        self::assertCount(4, $restFrames);
        self::assertSame(
            array_map(fn (array $frame): array => $this->semantic($frame), $jsonRpcFrames),
            array_map(fn (array $frame): array => $this->semantic($frame), $restFrames),
        );
        self::assertSame('TASK_STATE_COMPLETED', $restFrames[3]['statusUpdate']['status']['state']);
        self::assertSame('answer: hi', $restFrames[2]['artifactUpdate']['artifact']['parts'][0]['text']);
    }

    #[Test]
    public function postgresqlTaskPersistenceSurvivesAcrossHandlerRequests(): void
    {
        // Create a task directly via the store, then fetch it via both handlers.
        $taskId = 'pg-persistence-task';
        $this->tasks->create($taskId, 'ctx-pg', 'tck-agent', 'persist-me', 'msg-pg');

        // Fetch via JSON-RPC GetTask.
        $jr = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 8,
            'method'  => 'GetTask',
            'params'  => ['id' => $taskId],
        ])));
        self::assertSame(200, $jr->getStatusCode());
        $jb = Requests::body($jr);
        self::assertSame($taskId, $jb['result']['id'] ?? null);

        // Fetch via REST GetTask.
        $rr = $this->restHandler()->handle(Requests::rest('GET', A2aProtocol::BASE_PATH . '/tasks/' . $taskId));
        self::assertSame(200, $rr->getStatusCode());
        $rb = Requests::body($rr);
        self::assertSame($taskId, $rb['task']['id'] ?? null);
    }

    /**
     * @return array{JsonRpcHandler, RestHandler}
     */
    private function handlers(): array
    {
        $tasks    = new PostgreSqlTaskStore([
            'host'     => getenv('A2A_PG_HOST') ?: 'localhost',
            'port'     => getenv('A2A_PG_PORT') ?: '5433',
            'dbname'   => getenv('A2A_PG_DBNAME') ?: 'a2a_forge_tck',
            'user'     => getenv('A2A_PG_USER') ?: 'postgres',
            'password' => getenv('A2A_PG_PASSWORD') ?: 'postgres',
        ]);
        $executor = ScriptedExecutor::ok();
        $service  = new TaskExecutionService($executor, $tasks, null, 'tck-agent');

        $objects    = new A2aObjectFactory();
        $versions   = new VersionNegotiator();
        $errors     = new ErrorResponseFactory();
        $responses  = new ResponseFactory();
        $streams    = new StreamFactory();
        $translator = new StreamFrameTranslator();
        $driver     = new SynchronousStreamingDriver();

        return [
            new JsonRpcHandler($service, $tasks, $objects, $versions, $errors, $responses, $streams, $translator, null, $driver, 1),
            new RestHandler($service, $tasks, $objects, $versions, $errors, $responses, $streams, A2aProtocol::BASE_PATH, $translator, null, $driver, 1),
        ];
    }

    /**
     * @return list<string>
     */
    private function semantic(array $frame): array
    {
        if (isset($frame['task'])) {
            return ['snapshot', $frame['task']['status']['state']];
        }

        if (isset($frame['statusUpdate'])) {
            return ['statusUpdate', $frame['statusUpdate']['status']['state']];
        }

        if (isset($frame['artifactUpdate'])) {
            $artifact = $frame['artifactUpdate']['artifact'];

            return [
                'artifactUpdate',
                $artifact['name'],
                array_column($artifact['parts'], 'text'),
                $frame['artifactUpdate']['lastChunk'],
            ];
        }

        if (isset($frame['message'])) {
            return ['message', $frame['message']['role'], array_column($frame['message']['parts'], 'text')];
        }

        return ['unknown'];
    }
}
