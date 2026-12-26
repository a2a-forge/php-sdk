<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Stream;

use A2aForge\Core\A2aError;
use A2aForge\Core\Artifact;
use A2aForge\Core\DataPart;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\Message;
use A2aForge\Core\Role;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskState;
use A2aForge\Mezzio\Stream\TaskEventStreamFactory;
use A2aForge\Mezzio\Stream\TaskStreamingService;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

use function array_map;
use function explode;
use function json_encode;
use function preg_split;
use function count;
use function str_starts_with;

final class TaskStreamingLifecycleTest extends TestCase
{
    private const TASK_ID = 'task-lifecycle';

    private InMemoryTaskStore $store;

    private TaskStreamingService $service;

    protected function setUp(): void
    {
        $this->store = new InMemoryTaskStore();
        $this->store->create(self::TASK_ID, 'ctx-1', 'agent-1', 'input', 'msg-1');

        $this->service = new TaskStreamingService(
            tasks: $this->store,
            cursorReader: $this->store,
            service: new TaskExecutionService(ScriptedExecutor::ok(), $this->store, null, 'agent-1'),
            pollIntervalMs: 1,
            pageSize: 2,
        );
    }

    private function subscribe(): StreamInterface
    {
        return $this->service->startForSubscribe(self::TASK_ID, TaskEventStreamFactory::sseChunk(...));
    }

    private function appendState(TaskState $state, string $text = ''): void
    {
        $this->store->appendEvent(self::TASK_ID, new ExecutionEvent(
            self::TASK_ID,
            'ctx-1',
            ExecutionEventType::StateChanged,
            state: $state,
        ));
        $this->store->transition(self::TASK_ID, $state, $text);
    }

    private function appendMessage(Message $message): void
    {
        $this->store->appendEvent(self::TASK_ID, new ExecutionEvent(
            self::TASK_ID,
            'ctx-1',
            ExecutionEventType::Message,
            message: $message,
        ));
    }

    private function appendArtifact(Artifact $artifact, bool $append = false, ?bool $lastChunk = null): void
    {
        $this->store->appendEvent(self::TASK_ID, new ExecutionEvent(
            self::TASK_ID,
            'ctx-1',
            ExecutionEventType::ArtifactUpdate,
            artifact: $artifact,
            artifactAppend: $append,
            artifactLastChunk: $lastChunk,
        ));
    }

    private function firstFrame(StreamInterface $stream): array
    {
        $chunk = $stream->read(8192);
        self::assertNotSame('', $chunk, 'stream yielded its first frame');
        self::assertStringStartsWith('data: ', $chunk);

        return json_decode(substr($chunk, 6), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function framesFromBody(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }

        $frames = [];
        foreach (preg_split('/\n\n/', $body) ?: [] as $chunk) {
            $line = explode("\n", $chunk, 2)[0];
            self::assertTrue(str_starts_with($line, 'data: '));
            $frames[] = json_decode(substr($line, 6), true, 512, JSON_THROW_ON_ERROR);
        }

        return $frames;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function frames(StreamInterface $stream): array
    {
        return $this->framesFromBody((string) $stream);
    }

    /**
     * @return list<string>
     */
    private function kinds(array $frames): array
    {
        return array_map(
            static fn (array $frame): string => match (true) {
                isset($frame['task']) => 'snapshot',
                isset($frame['statusUpdate']) => 'statusUpdate',
                isset($frame['artifactUpdate']) => 'artifactUpdate',
                isset($frame['message']) => 'message',
                default => 'unknown',
            },
            $frames,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(array $frame): array
    {
        $normalized = [];
        foreach ($frame as $key => $value) {
            if ($key === 'timestamp') {
                continue;
            }
            $normalized[$key] = is_array($value) ? $this->normalize($value) : $value;
        }

        return $normalized;
    }

    #[Test]
    public function terminalFailedIsDeliveredOnceAndStreamEndsWithoutExtraFrames(): void
    {
        $stream = $this->subscribe();
        $first  = $this->firstFrame($stream);
        self::assertSame('TASK_STATE_SUBMITTED', $first['task']['status']['state']);

        $this->appendState(TaskState::Working, 'working');
        $this->appendMessage(Message::text('thinking', 'ctx-1', role: 'agent'));
        $this->appendState(TaskState::Failed, 'boom');

        $tail = $this->framesFromBody((string) $stream);

        self::assertSame(['statusUpdate', 'artifactUpdate', 'statusUpdate'], $this->kinds($tail));
        self::assertSame('TASK_STATE_WORKING', $tail[0]['statusUpdate']['status']['state']);

        $artifact = $tail[1]['artifactUpdate']['artifact'];
        self::assertSame(self::TASK_ID, $artifact['artifactId']);
        self::assertSame('assistant', $artifact['name']);
        self::assertSame('thinking', $artifact['parts'][0]['text']);
        self::assertTrue($tail[1]['artifactUpdate']['lastChunk']);

        self::assertSame('TASK_STATE_FAILED', $tail[2]['statusUpdate']['status']['state']);
        self::assertSame(1, count(array_filter(
            $tail,
            static fn (array $frame): bool => ($frame['statusUpdate']['status']['state'] ?? null) === 'TASK_STATE_FAILED',
        )));
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function textOnlyMessageBecomesArtifactUpdateAndNonTextMessageBecomesMessage(): void
    {
        $stream = $this->subscribe();
        $this->firstFrame($stream);

        $this->appendMessage(Message::text('plain answer', 'ctx-1', role: 'agent'));
        $this->appendMessage(new Message(
            messageId: 'msg-data',
            role: Role::Agent,
            parts: [new DataPart(['answer' => 42])],
            contextId: 'ctx-1',
            taskId: self::TASK_ID,
        ));
        $this->appendMessage(Message::text('', 'ctx-1', role: 'agent'));
        $this->appendState(TaskState::Failed, 'boom');

        $frames = $this->frames($stream);
        self::assertSame(['artifactUpdate', 'message', 'statusUpdate'], $this->kinds($frames));

        $artifact = $frames[0]['artifactUpdate']['artifact'];
        self::assertSame('assistant', $artifact['name']);
        self::assertSame('plain answer', $artifact['parts'][0]['text']);
        self::assertTrue($frames[0]['artifactUpdate']['lastChunk']);

        $message = $frames[1]['message'];
        self::assertSame('msg-data', $message['messageId']);
        self::assertSame(Role::Agent->value, $message['role']);
        self::assertSame(['answer' => 42], $message['parts'][0]['data']);
        self::assertSame('TASK_STATE_FAILED', $frames[2]['statusUpdate']['status']['state']);
    }

    #[Test]
    public function subscribeWithPriorEventsJoinsAtSnapshotWithoutReplayingThem(): void
    {
        $this->appendState(TaskState::Working, 'working');
        $this->appendMessage(Message::text('prior', 'ctx-1', role: 'agent'));

        $stream = $this->subscribe();
        $first  = $this->firstFrame($stream);
        self::assertSame('TASK_STATE_WORKING', $first['task']['status']['state']);
        self::assertStringNotContainsString('prior', json_encode($first, JSON_THROW_ON_ERROR));

        $this->appendState(TaskState::Failed, 'boom');

        $frames = [$first, ...$this->framesFromBody((string) $stream)];
        foreach ($frames as $index => $frame) {
            self::assertStringNotContainsString('prior', json_encode($frame, JSON_THROW_ON_ERROR), "frame {$index}");
        }

        self::assertSame(['snapshot', 'statusUpdate'], $this->kinds($frames));
        self::assertSame('TASK_STATE_FAILED', $frames[1]['statusUpdate']['status']['state']);
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function concurrentSubscribersReceiveEquivalentSequencesAndClosingOneIsIndependent(): void
    {
        $a = $this->subscribe();
        $b = $this->subscribe();

        $firstA = $this->firstFrame($a);
        $firstB = $this->firstFrame($b);
        self::assertSame($firstA, $firstB);

        $this->appendState(TaskState::Working, 'working');
        $this->appendMessage(Message::text('shared', 'ctx-1', role: 'agent'));
        $this->appendState(TaskState::Failed, 'boom');

        $paused = $a->read(8192);
        self::assertNotSame('', $paused);

        $framesB = [$firstB, ...$this->framesFromBody((string) $b)];
        self::assertTrue($b->eof());

        $framesA = [
            $firstA,
            ...$this->framesFromBody($paused),
            ...$this->framesFromBody((string) $a),
        ];
        self::assertSame(
            array_map(fn (array $frame): array => $this->normalize($frame), $framesB),
            array_map(fn (array $frame): array => $this->normalize($frame), $framesA),
        );
        self::assertTrue($a->eof());
    }

    #[Test]
    public function reconnectJoinsAtCurrentSnapshotWithoutReplayingMissedFrames(): void
    {
        $old = $this->subscribe();
        $this->firstFrame($old);

        $this->appendState(TaskState::Working, 'working');
        $this->appendMessage(Message::text('missed', 'ctx-1', role: 'agent'));
        $old->close();

        $fresh = $this->subscribe();
        $first = $this->firstFrame($fresh);
        self::assertSame('TASK_STATE_WORKING', $first['task']['status']['state']);
        self::assertStringNotContainsString('missed', json_encode($first, JSON_THROW_ON_ERROR));

        $this->appendState(TaskState::Failed, 'boom');

        $frames = [$first, ...$this->framesFromBody((string) $fresh)];
        foreach ($frames as $index => $frame) {
            self::assertStringNotContainsString('missed', json_encode($frame, JSON_THROW_ON_ERROR), "frame {$index}");
        }

        self::assertSame(['snapshot', 'statusUpdate'], $this->kinds($frames));
        self::assertSame('TASK_STATE_FAILED', $frames[1]['statusUpdate']['status']['state']);
        self::assertTrue($fresh->eof());
    }

    #[Test]
    public function subscribeToTerminalTaskThrowsUnsupportedOperation(): void
    {
        $this->appendState(TaskState::Failed, 'boom');

        try {
            $this->subscribe();
            self::fail('subscribe() must reject a terminal task');
        } catch (A2aError $error) {
            self::assertSame('UNSUPPORTED_OPERATION', $error->reason);
        }
    }
}
