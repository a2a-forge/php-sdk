<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Handler;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\TaskState;
use A2aForge\Core\InMemoryTaskStore;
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
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BindingEquivalenceTest extends TestCase
{
    private InMemoryTaskStore $tasks;
    private ScriptedExecutor $executor;

    protected function setUp(): void
    {
        $this->tasks    = new InMemoryTaskStore();
        $this->executor = ScriptedExecutor::ok();
    }

    private function jsonRpcHandler(): JsonRpcHandler
    {
        $service = new TaskExecutionService($this->executor, $this->tasks, null, 'test-agent');
        return new JsonRpcHandler($service, $this->tasks, new A2aObjectFactory(), new VersionNegotiator(), new ErrorResponseFactory(), new ResponseFactory(), new StreamFactory(), new StreamFrameTranslator(), null, new SynchronousStreamingDriver(), 1);
    }

    private function restHandler(): RestHandler
    {
        $service = new TaskExecutionService($this->executor, $this->tasks, null, 'test-agent');
        return new RestHandler($service, $this->tasks, new A2aObjectFactory(), new VersionNegotiator(), new ErrorResponseFactory(), new ResponseFactory(), new StreamFactory(), A2aProtocol::BASE_PATH, new StreamFrameTranslator(), null, new SynchronousStreamingDriver(), 1);
    }

    #[Test]
    public function bothBindingsSupportSendMessage(): void
    {
        $jr = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => ['message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]]]])));
        $rr = $this->restHandler()->handle(Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json(['message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]]])));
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
        $jr = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'GetTask', 'params' => ['id' => 'nonexistent']])));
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
        $jr = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => ['message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]]]]), '0.9'));
        $rr = $this->restHandler()->handle(Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json(['message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]]]), '0.9'));
        $jb = Requests::body($jr);
        $rb = Requests::body($rr);
        self::assertSame(-32009, $jb['error']['code']);
        self::assertSame('VERSION_NOT_SUPPORTED', $rb['error']['details'][0]['reason']);
    }

    #[Test]
    public function bothBindingsDelegateAuthToHost(): void
    {
        $jr = $this->jsonRpcHandler()->handle(Requests::jsonRpc(Requests::json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => ['message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]]]])));
        $rr = $this->restHandler()->handle(Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_SEND, Requests::json(['message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]]])));
        self::assertSame(200, $jr->getStatusCode());
        self::assertSame(200, $rr->getStatusCode());
    }

    #[Test]
    public function streamingFrameSequencesAreEquivalentAcrossBindings(): void
    {
        [$jsonRpc] = $this->handlers();
        [, $rest] = $this->handlers();

        $jsonRpcResponse = $jsonRpc->handle(Requests::jsonRpc(Requests::json([
            'jsonrpc' => '2.0',
            'id'      => 'parity-1',
            'method'  => 'SendStreamingMessage',
            'params'  => ['message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]]],
        ])));

        $restResponse = $rest->handle(Requests::rest('POST', A2aProtocol::BASE_PATH . A2aProtocol::PATH_MESSAGE_STREAM, Requests::json([
            'message' => ['role' => 'ROLE_USER', 'parts' => [['text' => 'hi']]],
        ])));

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
            self::assertSame('parity-1', $envelope['id']);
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
        self::assertSame('answer: hi', $restFrames[2]['statusUpdate']['status']['message']['parts'][0]['text']);
    }

    /**
     * @return array{JsonRpcHandler, RestHandler}
     */
    private function handlers(): array
    {
        $tasks    = new InMemoryTaskStore();
        $executor = ScriptedExecutor::ok();
        $service  = new TaskExecutionService($executor, $tasks, null, 'test-agent');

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
