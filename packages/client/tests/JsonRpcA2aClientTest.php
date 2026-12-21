<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests;

use A2aForge\Client\Http\ResponseSizeExceededException;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Client\Protocol\Tests\Support\FakeBoundedClient;
use A2aForge\Client\Protocol\Tests\Support\FakePsr18Client;
use A2aForge\Client\Protocol\Tests\Support\FakeTransportException;
use A2aForge\Client\Protocol\Tests\Support\Responses;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionRequest;
use InvalidArgumentException;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function json_decode;
use function sprintf;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

final class JsonRpcA2aClientTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private static function config(array $overrides = []): ClientConfig
    {
        return ClientConfig::fromArray(array_merge(
            [
                'endpoint' => 'http://127.0.0.1:8080/a2a',
                'transport_timeout_seconds' => 330,
                'poll_interval_ms' => 10,
            ],
            $overrides,
        ));
    }

    private static function client(FakeBoundedClient|FakePsr18Client $http, ?ClientConfig $config = null): JsonRpcA2aClient
    {
        return new JsonRpcA2aClient(
            $config ?? self::config(),
            $http,
            new RequestFactory(),
            new StreamFactory(),
        );
    }

    private static function request(string $text = 'research fragmentation', ?string $taskId = null): ExecutionRequest
    {
        return new ExecutionRequest(
            A2aMessage::text($text, 'ctx-1', 'msg-1'),
            taskId: $taskId,
        );
    }

    /**
     * @param array<string, mixed> $statusExtra
     * @param array<string, mixed> $taskExtra
     *
     * @return array<string, mixed>
     */
    private static function task(string $state, string $text = 'done', array $statusExtra = [], array $taskExtra = []): array
    {
        $status = array_merge([
            'state' => $state,
            'timestamp' => '2026-12-13T00:00:00.000Z',
            'message' => [
                'messageId' => 'resp-1',
                'contextId' => 'ctx-1',
                'role' => 'ROLE_AGENT',
                'parts' => [['text' => $text]],
            ],
        ], $statusExtra);

        return array_merge([
            'id' => 'task-1',
            'contextId' => 'ctx-1',
            'status' => $status,
        ], $taskExtra);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodedRequest(FakeBoundedClient|FakePsr18Client $http, int $index = 0): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $http->requests[$index]->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    #[Test]
    public function blockingSendParsesCompletedTaskAndSendsProtocolHeaders(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_COMPLETED', 'fragmentation report', [], [
                'artifacts' => [[
                    'artifactId' => 'task-1',
                    'name' => 'result',
                    'parts' => [['text' => 'fragmentation report']],
                ]],
            ])),
        ]);

        $result = self::client($http)->sendMessage(self::request());

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('task-1', $result->taskId);
        self::assertSame('ctx-1', $result->contextId);
        self::assertSame('fragmentation report', $result->text());
        self::assertCount(1, $result->artifacts);
        self::assertFalse(isset($result->metadata[JsonRpcA2aClient::META_STATE_UNMAPPED]));

        $sent = self::decodedRequest($http);
        self::assertSame('2.0', $sent['jsonrpc']);
        self::assertSame('SendMessage', $sent['method']);
        self::assertSame('ROLE_USER', $sent['params']['message']['role']);
        self::assertSame('msg-1', $sent['params']['message']['messageId']);
        self::assertSame('ctx-1', $sent['params']['message']['contextId']);
        self::assertFalse(isset($sent['params']['configuration']));

        $request = $http->requests[0];
        self::assertSame('http://127.0.0.1:8080/a2a', (string) $request->getUri());
        self::assertSame('1.0', $request->getHeaderLine('A2A-Version'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame([330.0], $http->timeouts);
    }

    #[Test]
    public function budgetedSendSubmitsThenPollsUntilTerminal(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_SUBMITTED', '')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_COMPLETED', 'final answer')),
        ]);

        $result = self::client($http)->sendMessage(self::request(), 30.0);

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('final answer', $result->text());
        self::assertCount(3, $http->requests);

        $submit = self::decodedRequest($http, 0);
        self::assertSame(true, $submit['params']['configuration']['returnImmediately']);

        $poll = self::decodedRequest($http, 1);
        self::assertSame('GetTask', $poll['method']);
        self::assertSame('task-1', $poll['params']['id']);
    }

    #[Test]
    public function budgetedSendExpiryReturnsStillRunningWithServerHandle(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_SUBMITTED', '')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
        ]);

        $result = self::client($http)->sendMessage(self::request(), 0.05);

        self::assertFalse($result->isTerminal());
        self::assertSame(A2aTaskState::Working, $result->state);
        self::assertSame('task-1', $result->taskId);
        self::assertTrue($result->metadata[JsonRpcA2aClient::META_STILL_RUNNING]);
        self::assertNull($result->error);
    }

    #[Test]
    public function budgetCapsPerRequestTimeoutAtRemainingBudget(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_COMPLETED', 'instant')),
        ]);

        self::client($http)->sendMessage(self::request(), 7.5);

        self::assertSame([7.5], $http->timeouts);
    }

    #[DataProvider('invalidBudgets')]
    #[Test]
    public function invalidBudgetsThrowBeforeAnyIo(float $budget): void
    {
        $http = new FakeBoundedClient([]);

        try {
            self::client($http)->sendMessage(self::request(), $budget);
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $http->requests);
        }
    }

    /**
     * @return array<string, array{float}>
     */
    public static function invalidBudgets(): array
    {
        return [
            'zero' => [0.0],
            'negative' => [-1.0],
            'infinite' => [INF],
            'nan' => [NAN],
        ];
    }

    #[Test]
    public function blockingTimeoutWithoutHandleIsTransportFailureNotFabricatedHandle(): void
    {
        $http = new FakeBoundedClient([FakeTransportException::timedOut()]);

        $result = self::client($http)->sendMessage(self::request());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('', $result->taskId);
        self::assertSame(JsonRpcA2aClient::TRANSPORT_TIMEOUT, $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR]);
        self::assertNotNull($result->error);
    }

    #[Test]
    public function blockingTimeoutWithContinuationTaskIdReturnsStillRunning(): void
    {
        $http = new FakeBoundedClient([FakeTransportException::timedOut()]);

        $result = self::client($http)->sendMessage(self::request('continue please', 'task-9'));

        self::assertSame(A2aTaskState::Working, $result->state);
        self::assertSame('task-9', $result->taskId);
        self::assertTrue($result->metadata[JsonRpcA2aClient::META_STILL_RUNNING]);
        self::assertSame(JsonRpcA2aClient::TRANSPORT_TIMEOUT, $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR]);
        self::assertNull($result->error);
    }

    #[Test]
    public function submitTaskIsAsyncAndHonoursMessageIdOverride(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_SUBMITTED', '')),
        ]);

        $result = self::client($http)->submitTask(self::request(), 'explicit-msg-42');

        self::assertSame(A2aTaskState::Submitted, $result->state);

        $sent = self::decodedRequest($http);
        self::assertSame('explicit-msg-42', $sent['params']['message']['messageId']);
        self::assertSame(true, $sent['params']['configuration']['returnImmediately']);
    }

    #[Test]
    public function submitTransportFailureIsFailedResultWithConnectionCategory(): void
    {
        $http = new FakeBoundedClient([FakeTransportException::connectionRefused()]);

        $result = self::client($http)->submitTask(self::request());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_CONNECTION,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function responseSizeViolationIsCategorized(): void
    {
        $http = new FakeBoundedClient([new ResponseSizeExceededException(10, 11)]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_RESPONSE_TOO_LARGE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function remoteTaskNotFoundPreservesCodeAndReason(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcError(404, 'The specified task ID does not exist or is not accessible: nope', [
                'code' => 404,
                'status' => 'NOT_FOUND',
                'message' => 'The specified task ID does not exist or is not accessible: nope',
                'details' => [[
                    '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason' => 'TASK_NOT_FOUND',
                    'domain' => 'a2a-protocol.org',
                    'metadata' => ['taskId' => 'nope'],
                ]],
            ], 404),
        ]);

        $result = self::client($http)->getTask('nope', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('nope', $result->taskId);
        self::assertSame(404, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertSame('TASK_NOT_FOUND', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
        self::assertSame(404, $result->metadata[JsonRpcA2aClient::META_HTTP_STATUS]);
        self::assertNotNull($result->error);
        self::assertStringContainsString('does not exist', $result->error->getMessage());
    }

    #[Test]
    public function pythonSdkErrorDataListFormatPreservesReason(): void
    {
        // Python SDK serializes error.data as a list of ErrorInfo objects
        // directly, not wrapped in a google.rpc.Status object with a
        // `details` key.
        $http = new FakeBoundedClient([
            Responses::rpcError(-32002, 'Task cannot be canceled: nope', [
                [
                    '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason' => 'TASK_NOT_CANCELABLE',
                    'domain' => 'a2a-protocol.org',
                    'metadata' => ['taskId' => 'nope'],
                ],
            ], 400),
        ]);

        $result = self::client($http)->cancelTask('nope', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(-32002, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertSame('TASK_NOT_CANCELABLE', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
        self::assertSame(400, $result->metadata[JsonRpcA2aClient::META_HTTP_STATUS]);
    }

    #[Test]
    public function errorDataUnknownDetailTypeYieldsNoReason(): void
    {
        // A detail with an unrecognized @type must not be treated as ErrorInfo
        // under canonical A2A v1.0 parsing.
        $http = new FakeBoundedClient([
            Responses::rpcError(500, 'Internal error', [
                [
                    '@type' => 'type.googleapis.com/something.Else',
                    'reason' => 'UNKNOWN_REASON',
                ],
            ], 500),
        ]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(500, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertFalse(array_key_exists(JsonRpcA2aClient::META_REMOTE_ERROR_REASON, $result->metadata));
    }

    #[Test]
    public function errorDataEmptyListReturnsNoReason(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcError(500, 'Internal error', [], 500),
        ]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(500, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertFalse(array_key_exists(JsonRpcA2aClient::META_REMOTE_ERROR_REASON, $result->metadata));
    }

    #[Test]
    public function errorDataMultipleDetailEntriesUsesFirstReason(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcError(400, 'Multiple errors', [
                [
                    '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason' => 'FIRST_REASON',
                ],
                [
                    '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason' => 'SECOND_REASON',
                ],
            ], 400),
        ]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('FIRST_REASON', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
    }

    #[Test]
    public function forgeErrorDataDetailsFormatStillWorks(): void
    {
        // Forge server format: error.data is a google.rpc.Status object
        // with a `details` array containing ErrorInfo objects.
        $http = new FakeBoundedClient([
            Responses::rpcError(404, 'Task not found', [
                'code' => 404,
                'status' => 'NOT_FOUND',
                'message' => 'Task not found',
                'details' => [[
                    '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason' => 'TASK_NOT_FOUND',
                    'domain' => 'a2a-protocol.org',
                ]],
            ], 404),
        ]);

        $result = self::client($http)->getTask('ghost', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('TASK_NOT_FOUND', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
    }

    #[Test]
    public function cancelTaskParsesCanceledState(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_CANCELED', 'cancelled')),
        ]);

        $result = self::client($http)->cancelTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Canceled, $result->state);

        $sent = self::decodedRequest($http);
        self::assertSame('CancelTask', $sent['method']);
        self::assertSame('task-1', $sent['params']['id']);
    }

    #[Test]
    public function waitForTaskPollsThroughTransportFailureUntilTerminal(): void
    {
        $http = new FakeBoundedClient([
            FakeTransportException::connectionRefused(),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_COMPLETED', 'arrived')),
        ]);

        $result = self::client($http)->waitForTask('task-1', 'ctx-1', 30.0, 10);

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('arrived', $result->text());
        self::assertCount(3, $http->requests);
    }

    #[Test]
    public function waitForTaskExpiryReturnsStillRunningWithLastState(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
            Responses::rpcTask(self::task('TASK_STATE_WORKING', 'working')),
        ]);

        $result = self::client($http)->waitForTask('task-1', 'ctx-1', 0.05, 10);

        self::assertSame(A2aTaskState::Working, $result->state);
        self::assertTrue($result->metadata[JsonRpcA2aClient::META_STILL_RUNNING]);
    }

    #[Test]
    public function waitForTaskValidatesArguments(): void
    {
        $client = self::client(new FakeBoundedClient([]));

        foreach ([[0.0, 500], [-1.0, 500], [INF, 500], [30.0, 0], [30.0, -5]] as [$timeout, $interval]) {
            try {
                $client->waitForTask('task-1', 'ctx-1', $timeout, $interval);
                self::fail(sprintf('Expected InvalidArgumentException for %s/%s.', $timeout, $interval));
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    #[Test]
    public function invalidSuccessPayloadIsInvalidResponseFailure(): void
    {
        $http = new FakeBoundedClient([Responses::raw('not json at all', 200)]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    #[Test]
    public function httpErrorWithoutEnvelopeIsHttpErrorFailure(): void
    {
        $http = new FakeBoundedClient([Responses::raw('proxy exploded', 502)]);

        $result = self::client($http)->sendMessage(self::request());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_HTTP_ERROR,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
        self::assertSame(502, $result->metadata[JsonRpcA2aClient::META_HTTP_STATUS]);
    }

    #[Test]
    public function bareTaskResultIsTolerated(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcBareTask(self::task('TASK_STATE_COMPLETED', 'bare')),
        ]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('bare', $result->text());
    }

    #[Test]
    public function plainPsr18TransportIsUsedWithoutTimeoutClaim(): void
    {
        $http = new FakePsr18Client([
            Responses::rpcTask(self::task('TASK_STATE_COMPLETED', 'plain')),
        ]);

        $result = self::client($http)->sendMessage(self::request());

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertCount(1, $http->requests);
    }

    #[Test]
    public function messageResponseIsParsedAsCompletedTask(): void
    {
        $http = new FakeBoundedClient([
            self::rpcMessage([
                'messageId' => 'resp-1',
                'contextId' => 'ctx-1',
                'role' => 'ROLE_AGENT',
                'parts' => [['text' => 'research: research fragmentation']],
                'taskId' => 'task-42',
            ]),
        ]);

        $result = self::client($http)->sendMessage(self::request());

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('task-42', $result->taskId);
        self::assertSame('ctx-1', $result->contextId);
        self::assertSame('research: research fragmentation', $result->text());
        self::assertCount(1, $result->messages);
        self::assertSame('ROLE_AGENT', $result->messages[0]->role);
        self::assertFalse(isset($result->metadata[JsonRpcA2aClient::META_STATE_UNMAPPED]));
        self::assertCount(1, $http->requests);
    }

    #[Test]
    public function messageResponsePreservesWireTaskId(): void
    {
        $http = new FakeBoundedClient([
            self::rpcMessage([
                'messageId' => 'resp-9',
                'contextId' => 'ctx-9',
                'role' => 'ROLE_AGENT',
                'parts' => [['text' => 'research: deep dive']],
                'taskId' => 'wire-task-7',
            ]),
        ]);

        // Request carries no taskId; the wire taskId must come from the message.
        $request = new ExecutionRequest(
            A2aMessage::text('deep dive', 'ctx-9', 'msg-9'),
        );

        $result = self::client($http)->sendMessage($request);

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('wire-task-7', $result->taskId);
        self::assertSame('ctx-9', $result->contextId);
        self::assertSame('research: deep dive', $result->text());
    }

    #[Test]
    public function messageResponseWithoutTaskIdFallsBackToRequestTaskId(): void
    {
        $http = new FakeBoundedClient([
            self::rpcMessage([
                'messageId' => 'resp-8',
                'contextId' => 'ctx-8',
                'role' => 'ROLE_AGENT',
                'parts' => [['text' => 'research: no task id']],
            ]),
        ]);

        $result = self::client($http)->sendMessage(self::request('no task id', 'fallback-task'));

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('fallback-task', $result->taskId);
        self::assertSame('ctx-8', $result->contextId);
        self::assertSame('research: no task id', $result->text());
    }

    #[Test]
    public function malformedMessageResponseIsInvalidResponseFailure(): void
    {
        // result.message exists but is not a valid message object (no parts).
        $http = new FakeBoundedClient([
            Responses::raw(
                json_encode([
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'result' => ['message' => ['role' => 'ROLE_AGENT']],
                ], JSON_THROW_ON_ERROR),
                200,
            ),
        ]);

        $result = self::client($http)->sendMessage(self::request());

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(
            JsonRpcA2aClient::TRANSPORT_INVALID_RESPONSE,
            $result->metadata[JsonRpcA2aClient::META_TRANSPORT_ERROR],
        );
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function rpcMessage(array $message, int $status = 200): ResponseInterface
    {
        return (new ResponseFactory())->createResponse($status)->withBody(
            (new StreamFactory())->createStream(
                json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['message' => $message]], JSON_THROW_ON_ERROR),
            ),
        );
    }

    /**
     * F-A9 matrix (E6.5 decision §5): every lossy row maps to Failed with
     * both metadata keys and the pinned raw encoding; recognized states
     * carry neither key.
     *
     * @param array<string, mixed> $statusOverride Replaces/merges status fields; `__remove_state` simulates a missing state key.
     * @param array<string, mixed> $expectedMetadata
     */
    #[DataProvider('fa9Matrix')]
    #[Test]
    public function fa9LossyStateMapping(array $statusOverride, A2aTaskState $expectedState, array $expectedMetadata): void
    {
        $task = self::task('TASK_STATE_COMPLETED', 'x');

        if (($statusOverride['__remove_state'] ?? false) === true) {
            unset($task['status']['state'], $statusOverride['__remove_state']);
        }

        $task['status'] = array_merge($task['status'], $statusOverride);

        $http = new FakeBoundedClient([Responses::rpcTask($task)]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame($expectedState, $result->state);
        self::assertSame($expectedMetadata, array_intersect_key($result->metadata, $expectedMetadata));

        if ($expectedMetadata === []) {
            self::assertFalse(isset($result->metadata[JsonRpcA2aClient::META_STATE_UNMAPPED]));
            self::assertFalse(isset($result->metadata[JsonRpcA2aClient::META_REMOTE_STATE_RAW]));
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, A2aTaskState, array<string, mixed>}>
     */
    public static function fa9Matrix(): array
    {
        $unmapped = static fn (string $raw): array => [
            JsonRpcA2aClient::META_STATE_UNMAPPED => true,
            JsonRpcA2aClient::META_REMOTE_STATE_RAW => $raw,
        ];

        return [
            'missing state key' => [['__remove_state' => true], A2aTaskState::Failed, $unmapped('<missing>')],
            'null state' => [['state' => null], A2aTaskState::Failed, $unmapped('<missing>')],
            'int state' => [['state' => 42], A2aTaskState::Failed, $unmapped('42')],
            'bool state' => [['state' => true], A2aTaskState::Failed, $unmapped('true')],
            'array state' => [['state' => ['weird' => 1]], A2aTaskState::Failed, $unmapped('{"weird":1}')],
            'empty string state' => [['state' => ''], A2aTaskState::Failed, $unmapped('')],
            'unknown future state' => [['state' => 'TASK_STATE_FUTURE'], A2aTaskState::Failed, $unmapped('TASK_STATE_FUTURE')],
            'unspecified state' => [['state' => 'TASK_STATE_UNSPECIFIED'], A2aTaskState::Failed, $unmapped('TASK_STATE_UNSPECIFIED')],
            'recognized failed has no keys' => [['state' => 'TASK_STATE_FAILED'], A2aTaskState::Failed, []],
            'recognized completed has no keys' => [['state' => 'TASK_STATE_COMPLETED'], A2aTaskState::Completed, []],
            'recognized rejected has no keys' => [['state' => 'TASK_STATE_REJECTED'], A2aTaskState::Rejected, []],
        ];
    }

    #[Test]
    public function fa9RawValueIsCappedAt256Chars(): void
    {
        $long = str_repeat('X', 500);
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task($long)),
        ]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(str_repeat('X', 256), $result->metadata[JsonRpcA2aClient::META_REMOTE_STATE_RAW]);
    }

    #[Test]
    public function historyMessagesAreAppendedAfterStatusMessage(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_COMPLETED', 'latest', [], [
                'history' => [[
                    'messageId' => 'hist-1',
                    'contextId' => 'ctx-1',
                    'role' => 'ROLE_USER',
                    'parts' => [['text' => 'original question']],
                ]],
            ])),
        ]);

        $result = self::client($http)->getTask('task-1', 'ctx-1');

        self::assertCount(2, $result->messages);
        self::assertSame('original question', $result->messages[1]->plainText());
    }

    #[Test]
    public function acceptedOutputModesRideInConfiguration(): void
    {
        $http = new FakeBoundedClient([
            Responses::rpcTask(self::task('TASK_STATE_COMPLETED', 'x')),
        ]);

        $request = new ExecutionRequest(
            A2aMessage::text('hi', 'ctx-1', 'msg-9'),
            acceptedOutputModes: ['text/plain', 'application/json'],
        );

        self::client($http)->sendMessage($request);

        $sent = self::decodedRequest($http);
        self::assertSame(['text/plain', 'application/json'], $sent['params']['configuration']['acceptedOutputModes']);
        self::assertFalse(isset($sent['params']['configuration']['returnImmediately']));
    }

    #[Test]
    public function canonicalErrorInfoArrayParsesReason(): void
    {
        // Canonical A2A v1.0: error.data is a list of ErrorInfo detail objects.
        $http = new FakeBoundedClient([
            Responses::rpcError(-32001, 'Task not found', [
                [
                    '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason' => 'TASK_NOT_FOUND',
                    'domain' => 'a2a-protocol.org',
                    'metadata' => ['taskId' => 'missing-task'],
                ],
            ], 404),
        ]);

        $result = self::client($http)->getTask('missing-task', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(-32001, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertSame('TASK_NOT_FOUND', $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_REASON]);
    }

    #[Test]
    public function canonicalErrorInfoArrayUnknownTypeYieldsNoReason(): void
    {
        // A detail with an unrecognized @type must not be treated as ErrorInfo.
        $http = new FakeBoundedClient([
            Responses::rpcError(-32001, 'Task not found', [
                [
                    '@type' => 'type.googleapis.com/something.Else',
                    'reason' => 'NOT_ERROR_INFO',
                ],
            ], 404),
        ]);

        $result = self::client($http)->getTask('missing-task', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(-32001, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertFalse(array_key_exists(JsonRpcA2aClient::META_REMOTE_ERROR_REASON, $result->metadata));
    }

    #[Test]
    public function canonicalErrorInfoArrayMissingTypeYieldsNoReason(): void
    {
        // A detail without @type must not be treated as ErrorInfo.
        $http = new FakeBoundedClient([
            Responses::rpcError(-32001, 'Task not found', [
                [
                    'reason' => 'NO_TYPE',
                ],
            ], 404),
        ]);

        $result = self::client($http)->getTask('missing-task', 'ctx-1');

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame(-32001, $result->metadata[JsonRpcA2aClient::META_REMOTE_ERROR_CODE]);
        self::assertFalse(array_key_exists(JsonRpcA2aClient::META_REMOTE_ERROR_REASON, $result->metadata));
    }
}
