<?php

declare(strict_types=1);

namespace AppTest;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\ErrorResponseFactory;
use A2aForge\Mezzio\Handler\JsonRpcHandler;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Mezzio\Tests\Support\Requests;
use A2aForge\Mezzio\Tests\Support\SynchronousStreamingDriver;
use A2aForge\Mezzio\VersionNegotiator;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function tempnam;
use function unlink;

final class JsonRpcHandlerTest extends TestCase
{
    private SqliteTaskStore $tasks;
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = tempnam(sys_get_temp_dir(), 'a2a_jsonrpc_test_');
        unlink($this->dbPath);
        $this->tasks = new SqliteTaskStore($this->dbPath);
    }

    protected function tearDown(): void
    {
        unset($this->tasks);
        @unlink($this->dbPath);
    }

    private function jsonRpcHandler(): JsonRpcHandler
    {
        $service = new TaskExecutionService(new ScriptedExecutor(), $this->tasks, null, 'test-agent');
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

    #[Test]
    public function sendMessageReturnsCorrectJsonRpcResponse(): void
    {
        $params = [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'SendMessage',
            'params'  => [
                'message' => [
                    'role'  => 'ROLE_USER',
                    'parts' => [['text' => 'hello']],
                    'messageId' => 'client-msg-1',
                ],
            ],
        ];

        $response = $this->jsonRpcHandler()->handle(
            Requests::jsonRpc(Requests::json($params))
        );

        self::assertSame(200, $response->getStatusCode());
        $body = Requests::body($response);
        self::assertArrayHasKey('jsonrpc', $body);
        self::assertSame('2.0', $body['jsonrpc']);
        self::assertSame(1, $body['id']);
        self::assertArrayHasKey('result', $body);
        self::assertArrayNotHasKey('error', $body);
    }

    #[Test]
    public function getTaskReturnsCorrectTaskStructure(): void
    {
        // First create a task
        $sendParams = [
            'jsonrpc' => '2.0',
            'id'      => 2,
            'method'  => 'SendMessage',
            'params'  => [
                'message' => [
                    'role'  => 'ROLE_USER',
                    'parts' => [['text' => 'get-me']],
                    'messageId' => 'client-msg-2',
                ],
            ],
        ];
        $sendResponse = $this->jsonRpcHandler()->handle(
            Requests::jsonRpc(Requests::json($sendParams))
        );
        $sendBody = Requests::body($sendResponse);
        $taskId = $sendBody['result']['message']['taskId'] ?? $sendBody['result']['task']['id'] ?? null;
        self::assertNotNull($taskId);

        // Now fetch it
        $getParams = [
            'jsonrpc' => '2.0',
            'id'      => 3,
            'method'  => 'GetTask',
            'params'  => ['id' => $taskId],
        ];
        $getResponse = $this->jsonRpcHandler()->handle(
            Requests::jsonRpc(Requests::json($getParams))
        );
        self::assertSame(200, $getResponse->getStatusCode());
        $getBody = Requests::body($getResponse);
        self::assertArrayHasKey('result', $getBody);
        self::assertSame($taskId, $getBody['result']['id']);
    }

    #[Test]
    public function getTaskNonexistentReturnsTaskNotFoundError(): void
    {
        $params = [
            'jsonrpc' => '2.0',
            'id'      => 4,
            'method'  => 'GetTask',
            'params'  => ['id' => 'nonexistent-task'],
        ];

        $response = $this->jsonRpcHandler()->handle(
            Requests::jsonRpc(Requests::json($params))
        );
        self::assertSame(200, $response->getStatusCode());
        $body = Requests::body($response);
        self::assertArrayHasKey('error', $body);
        self::assertSame(-32001, $body['error']['code']);
    }

    #[Test]
    public function unsupportedVersionReturnsVersionNotSupportedError(): void
    {
        $params = [
            'jsonrpc' => '2.0',
            'id'      => 5,
            'method'  => 'SendMessage',
            'params'  => [
                'message' => [
                    'role'  => 'ROLE_USER',
                    'parts' => [['text' => 'bad version']],
                    'messageId' => 'client-msg-3',
                ],
            ],
        ];

        $response = $this->jsonRpcHandler()->handle(
            Requests::jsonRpc(Requests::json($params), '0.9')
        );
        self::assertSame(200, $response->getStatusCode());
        $body = Requests::body($response);
        self::assertArrayHasKey('error', $body);
        self::assertSame(-32009, $body['error']['code']);
    }

    #[Test]
    public function cancelTaskNonexistentReturnsError(): void
    {
        $params = [
            'jsonrpc' => '2.0',
            'id'      => 6,
            'method'  => 'CancelTask',
            'params'  => ['id' => 'nonexistent-cancel'],
        ];

        $response = $this->jsonRpcHandler()->handle(
            Requests::jsonRpc(Requests::json($params))
        );
        self::assertSame(200, $response->getStatusCode());
        $body = Requests::body($response);
        self::assertArrayHasKey('error', $body);
        self::assertSame(-32001, $body['error']['code']);
    }
}
