<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Stream;

use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Mezzio\Stream\TaskEventStreamFactory;
use A2aForge\Mezzio\Tests\Support\StubCursorReader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function substr_count;

/**
 * Cursor-tail behaviour against the real (in-memory) cursor
 * reader: live appends between reads, terminal draining,
 * diagnostic rows advancing the cursor without frames, and
 * max-lifetime termination.
 */
final class TaskEventStreamFactoryTest extends TestCase
{
    private InMemoryTaskStore $store;

    private TaskEventStreamFactory $factory;

    private string $taskId = 'task-1';

    protected function setUp(): void
    {
        $this->store   = new InMemoryTaskStore();
        $this->factory = new TaskEventStreamFactory($this->store);
        $this->store->create($this->taskId, 'ctx-1', 'agent-1', 'input', 'msg-1');
    }

    private function appendWorking(): void
    {
        $this->store->appendEvent($this->taskId, new ExecutionEvent(
            $this->taskId,
            'ctx-1',
            ExecutionEventType::StateChanged,
            state: A2aTaskState::Working,
        ));
    }

    private function appendMessage(string $text): void
    {
        $this->store->appendEvent($this->taskId, new ExecutionEvent(
            $this->taskId,
            'ctx-1',
            ExecutionEventType::Message,
            message: A2aMessage::text($text, 'ctx-1'),
        ));
    }

    private function appendCompleted(): void
    {
        $this->store->appendEvent($this->taskId, new ExecutionEvent(
            $this->taskId,
            'ctx-1',
            ExecutionEventType::StateChanged,
            state: A2aTaskState::Completed,
        ));
        if ($this->store->get($this->taskId)->state === A2aTaskState::Submitted) {
            $this->store->transition($this->taskId, A2aTaskState::Working);
        }
        $this->store->transition($this->taskId, A2aTaskState::Completed, 'done');
    }

    /**
     * @return array<string, mixed>
     */
    private function initialFrame(): array
    {
        return ['task' => ['id' => $this->taskId, 'status' => ['state' => 'TASK_STATE_SUBMITTED']]];
    }

    private function stream(int $startCursor = 0, int $maxLifetime = 0): \Psr\Http\Message\StreamInterface
    {
        return $this->factory->create(
            $this->taskId,
            $this->initialFrame(),
            $startCursor,
            TaskEventStreamFactory::sseChunk(...),
            pollIntervalMs: 1,
            pageSize: 2,
            maxLifetimeSeconds: $maxLifetime,
        );
    }

    #[Test]
    public function liveAppendsBetweenReadsAreDeliveredInOrderAndTerminalDrains(): void
    {
        $stream = $this->stream();

        $first = $stream->read(8192);
        self::assertStringContainsString('"task"', $first);

        $this->appendWorking();
        $working = $stream->read(8192);
        self::assertStringContainsString('TASK_STATE_WORKING', $working);

        $this->appendMessage('tick 1');
        $tick = $stream->read(8192);
        self::assertStringContainsString('tick 1', $tick);

        $this->appendCompleted();
        $rest = $stream->getContents();
        self::assertStringContainsString('TASK_STATE_COMPLETED', $rest);
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function diagnosticRowsAdvanceCursorWithoutEmittingFrames(): void
    {
        $this->appendWorking();
        $this->store->appendDiagnostic($this->taskId, 'recovered-unknown', ['sequence' => 42]);
        $this->appendCompleted();

        $body = (string) $this->stream();

        self::assertStringNotContainsString('recovered-unknown', $body);
        self::assertStringContainsString('TASK_STATE_WORKING', $body);
        self::assertStringContainsString('TASK_STATE_COMPLETED', $body);
        self::assertStringNotContainsString('42', $body);
    }

    #[Test]
    public function startCursorSkipsEarlierEventsWithoutDuplication(): void
    {
        $this->appendWorking();
        $this->appendMessage('early');
        $cursorAfterEarly = $this->store->snapshotWithCursor($this->taskId)->databaseCursor;

        $this->appendMessage('late');
        $this->appendCompleted();

        $body = (string) $this->stream(startCursor: $cursorAfterEarly);

        self::assertStringNotContainsString('early', $body);
        self::assertStringNotContainsString('TASK_STATE_WORKING', $body);
        self::assertStringContainsString('late', $body);
        self::assertStringContainsString('TASK_STATE_COMPLETED', $body);
    }

    #[Test]
    public function terminalTaskWithUnreadEventsIsFullyDrainedBeforeEof(): void
    {
        $this->appendWorking();
        $this->appendMessage('m1');
        $this->appendMessage('m2');
        $this->appendCompleted();

        $body = (string) $this->stream();

        self::assertStringContainsString('m1', $body);
        self::assertStringContainsString('m2', $body);
        // Terminal state is conveyed by the status, not a non-spec 'final' flag (spec 4.2.1).
        self::assertStringContainsString('TASK_STATE_COMPLETED', $body);
    }

    #[Test]
    public function maxLifetimeTerminatesAnIdleStream(): void
    {
        // Task never progresses and never terminates: only the
        // initial frame may be emitted before the bound closes it.
        $body = (string) $this->stream(maxLifetime: 1);

        self::assertStringContainsString('"task"', $body);
        self::assertStringNotContainsString('WORKING', $body);
    }

    #[Test]
    public function maxLifetimeCutsABusyStreamWhileEventsKeepArriving(): void
    {
        // Deterministic clock: every read advances time by 10s and
        // the stub reader produces a fresh event on every page, so
        // the loop never takes the idle path. The lifetime bound
        // (25s) must still cut the stream: startedAt=10, iterations
        // at t=20 (10s elapsed, tick 1), t=30 (20s, tick 2), then
        // t=40 (30s > 25s) ends the stream before tick 3 is fetched.
        $stub              = new StubCursorReader($this->store);
        $stub->busyBacklog = true;

        $t       = 0.0;
        $now     = static function () use (&$t): float {
            $t += 10.0;

            return $t;
        };
        $factory = new TaskEventStreamFactory($stub, now: $now);

        $stream = $factory->create(
            $this->taskId,
            $this->initialFrame(),
            0,
            TaskEventStreamFactory::sseChunk(...),
            pollIntervalMs: 1,
            pageSize: 2,
            maxLifetimeSeconds: 25,
        );

        $body = (string) $stream;

        self::assertStringContainsString('"task"', $body);
        self::assertSame(2, substr_count($body, 'tick'));
        self::assertStringContainsString('tick 1', $body);
        self::assertStringContainsString('tick 2', $body);
        self::assertStringNotContainsString('tick 3', $body);
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function taskVanishingFromPageReadEndsStreamQuietly(): void
    {
        $stub                      = new StubCursorReader($this->store);
        $stub->eventsThrowNotFound = true;
        $factory                   = new TaskEventStreamFactory($stub);

        $stream = $factory->create(
            $this->taskId,
            $this->initialFrame(),
            0,
            TaskEventStreamFactory::sseChunk(...),
            pollIntervalMs: 1,
            pageSize: 2,
        );

        $body = (string) $stream;

        self::assertStringContainsString('"task"', $body);
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function taskVanishingFromSnapshotReadEndsStreamQuietly(): void
    {
        // Empty pages from the inner store send the loop into the
        // snapshot/terminal check, where the stub reports the task
        // as gone (deleted between poll iterations).
        $stub                       = new StubCursorReader($this->store);
        $stub->snapshotThrowsNotFound = true;
        $factory                    = new TaskEventStreamFactory($stub);

        $stream = $factory->create(
            $this->taskId,
            $this->initialFrame(),
            0,
            TaskEventStreamFactory::sseChunk(...),
            pollIntervalMs: 1,
            pageSize: 2,
        );

        $body = (string) $stream;

        self::assertStringContainsString('"task"', $body);
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function emitterLoopReadsNoEmptyChunks(): void
    {
        $this->appendWorking();
        $this->appendCompleted();

        $stream = $this->stream();
        $count  = 0;
        while (! $stream->eof()) {
            $chunk = $stream->read(2_097_152);
            self::assertNotSame('', $chunk);
            $count++;
        }

        self::assertGreaterThanOrEqual(3, $count);
    }
}
