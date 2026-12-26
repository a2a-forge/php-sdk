<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\A2aError;
use A2aForge\Core\Message;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\InMemoryTaskStore;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * S0/G3: optional database-sequence cursor reads on the in-memory
 * store. The storage-sqlite suite mirrors these semantics (parity).
 */
final class TaskEventCursorReaderTest extends TestCase
{
    private InMemoryTaskStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryTaskStore();
        $this->store->create('t-1', 'ctx-1', 'agent-1', 'input');
    }

    #[Test]
    public function eventsAfterRehydratesEveryEventFieldFromPersistedRows(): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: TaskState::Working,
            sequence: 7,
            metadata: ['phase' => 'retrieve'],
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Message,
            message: Message::text('hello world', 'ctx-1'),
            sequence: 8,
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new \A2aForge\Core\Artifact('a-1', [new \A2aForge\Core\TextPart('body')], 'report'),
            sequence: 9,
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Completed,
            state: TaskState::Completed,
            sequence: 10,
        ));

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame(4, $page->databaseCursor);
        self::assertCount(4, $page->events);

        self::assertSame(ExecutionEventType::Working, $page->events[0]->type);
        self::assertSame('t-1', $page->events[0]->taskId);
        self::assertSame('ctx-1', $page->events[0]->contextId);
        self::assertSame(TaskState::Working, $page->events[0]->state);
        self::assertSame(7, $page->events[0]->sequence);
        self::assertSame(['phase' => 'retrieve'], $page->events[0]->metadata);

        self::assertSame('hello world', $page->events[1]->message?->plainText());
        self::assertSame('ctx-1', $page->events[1]->message?->contextId);

        self::assertSame('report', $page->events[2]->artifact?->name);
        self::assertSame(TaskState::Completed, $page->events[3]->state);
    }

    #[Test]
    public function databaseCursorIsIndependentFromExecutionSequence(): void
    {
        // Execution sequences carry gaps (per-execution counter); the
        // database cursor counts persisted rows 1, 2, 3.
        foreach ([10, 20, 25] as $execSeq) {
            $this->store->appendEvent('t-1', new ExecutionEvent(
                't-1',
                'ctx-1',
                ExecutionEventType::Working,
                state: TaskState::Working,
                sequence: $execSeq,
            ));
        }

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame([10, 20, 25], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(3, $page->databaseCursor);
    }

    #[Test]
    public function pagingWalksAllRowsWithoutGapsOrDuplicates(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->appendWorking($i);
        }

        $seen   = [];
        $cursor = 0;
        $pages  = 0;
        do {
            $page = $this->store->eventsAfter('t-1', $cursor, 2);
            ++$pages;
            $cursor = $page->databaseCursor;
            foreach ($page->events as $event) {
                $seen[] = $event->sequence;
            }
        } while ($cursor < 5 && $pages < 10);

        self::assertSame([1, 2, 3, 4, 5], $seen);
        self::assertSame(5, $cursor);
        self::assertSame(3, $pages);
    }

    #[Test]
    public function diagnosticRowsAreSkippedButAdvanceTheCursor(): void
    {
        $this->appendWorking(1);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->store->appendDiagnostic('t-1', 'host_noise', ['x' => 1]);
        $this->appendWorking(2);

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame([1, 2], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(4, $page->databaseCursor, 'cursor must pass diagnostic rows');
    }

    #[Test]
    public function diagnosticOnlyPageAdvancesCursorAndTerminates(): void
    {
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'downstream']);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->appendWorking(9);

        $first = $this->store->eventsAfter('t-1', 0, 2);
        self::assertSame([], $first->events);
        self::assertSame(2, $first->databaseCursor);

        $second = $this->store->eventsAfter('t-1', $first->databaseCursor, 2);
        self::assertCount(1, $second->events);
        self::assertSame(9, $second->events[0]->sequence);
        self::assertSame(4, $second->databaseCursor);
    }

    #[Test]
    public function diagnosticTypedEventsAreNotReturnedAsNormalEvents(): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Diagnostic,
            metadata: ['raw_type' => 'task_state', 'data' => ['state' => 'x']],
        ));
        $this->appendWorking(3);

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertCount(1, $page->events);
        self::assertSame(3, $page->events[0]->sequence);
        self::assertSame(2, $page->databaseCursor);
    }

    #[Test]
    public function cursorAtOrBeyondEndReturnsEmptyPageWithUnchangedCursor(): void
    {
        $this->appendWorking(1);

        $atEnd = $this->store->eventsAfter('t-1', 1, 100);
        self::assertSame([], $atEnd->events);
        self::assertSame(1, $atEnd->databaseCursor);

        $beyond = $this->store->eventsAfter('t-1', 999, 100);
        self::assertSame([], $beyond->events);
        self::assertSame(999, $beyond->databaseCursor);
    }

    #[Test]
    public function invalidLimitAndCursorAreRejected(): void
    {
        foreach ([0, -1] as $badLimit) {
            try {
                $this->store->eventsAfter('t-1', 0, $badLimit);
                self::fail('expected InvalidArgumentException for limit ' . $badLimit);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('limit', $e->getMessage());
            }
        }

        try {
            $this->store->eventsAfter('t-1', -1, 10);
            self::fail('expected InvalidArgumentException for negative cursor');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Cursor', $e->getMessage());
        }
    }

    #[Test]
    public function unknownTaskIsTaskNotFoundForBothOperations(): void
    {
        foreach (
            [
            fn () => $this->store->eventsAfter('missing', 0, 10),
            fn () => $this->store->snapshotWithCursor('missing'),
            ] as $call
        ) {
            try {
                $call();
                self::fail('expected A2aError');
            } catch (A2aError $e) {
                self::assertSame(-32001, $e->rpcCode);
            }
        }
    }

    #[Test]
    public function emptyHistoryHasStableZeroCursor(): void
    {
        $snapshot = $this->store->snapshotWithCursor('t-1');
        self::assertSame('t-1', $snapshot->task->taskId);
        self::assertSame(0, $snapshot->databaseCursor);

        $page = $this->store->eventsAfter('t-1', 0, 10);
        self::assertSame([], $page->events);
        self::assertSame(0, $page->databaseCursor);
    }

    #[Test]
    public function snapshotCursorCoversExactlyTheEventsAppendedAfterIt(): void
    {
        $this->appendWorking(1);
        $this->appendWorking(2);

        $snapshot = $this->store->snapshotWithCursor('t-1');
        self::assertSame(2, $snapshot->databaseCursor);
        self::assertSame(TaskState::Submitted, $snapshot->task->state);

        $this->appendWorking(3);
        $this->store->appendDiagnostic('t-1', 'listener_failure', ['hook' => 'event']);
        $this->appendWorking(4);

        $page = $this->store->eventsAfter('t-1', $snapshot->databaseCursor, 100);
        self::assertSame([3, 4], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
        self::assertSame(5, $page->databaseCursor);
    }

    #[Test]
    public function orderIsAppendOrderEvenWhenExecutionSequencesAreNotMonotonic(): void
    {
        $this->appendWorking(30);
        $this->appendWorking(10);
        $this->appendWorking(20);

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertSame([30, 10, 20], array_map(static fn (ExecutionEvent $e): int => $e->sequence, $page->events));
    }

    #[Test]
    public function malformedNormalRowsAreLoudCorruptionNotFabricatedEvents(): void
    {
        // Enum-typed row without the persisted execution sequence.
        $this->store->appendDiagnostic('t-1', 'working', ['state' => 'TASK_STATE_WORKING']);

        try {
            $this->store->eventsAfter('t-1', 0, 100);
            self::fail('expected corruption to surface');
        } catch (A2aError $e) {
            self::assertSame(-32006, $e->rpcCode);
            self::assertStringContainsString('no integer execution sequence', $e->getMessage());
        }
    }

    #[Test]
    public function unparseablePersistedStateIsLoudCorruption(): void
    {
        $this->store->appendDiagnostic('t-1', 'completed', ['sequence' => 1, 'state' => 'TASK_STATE_BOGUS']);

        try {
            $this->store->eventsAfter('t-1', 0, 100);
            self::fail('expected corruption to surface');
        } catch (A2aError $e) {
            self::assertSame(-32006, $e->rpcCode);
            self::assertStringContainsString('unparseable state', $e->getMessage());
        }
    }

    #[Test]
    public function fileAndDataMessagePartsSurvivePersistedRoundTrip(): void
    {
        $parts = [
            new \A2aForge\Core\TextPart('see attachments'),
            new \A2aForge\Core\RawFilePart(base64_decode('aGVsbG8=', true), null, 'hello.txt', 'text/plain'),
            new \A2aForge\Core\DataPart(['key' => 'value', 'count' => 3]),
        ];

        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Message,
            message: new Message('msg-1', Role::Agent, $parts, 'ctx-1', null, ['origin' => 'test']),
            sequence: 3,
        ));

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertCount(1, $page->events);
        $message = $page->events[0]->message;
        self::assertNotNull($message);
        self::assertEquals($parts, $message->parts);
        self::assertSame('msg-1', $message->messageId);
        self::assertSame('ROLE_AGENT', $message->role->value);
        self::assertSame(['origin' => 'test'], $message->metadata);
    }

    #[Test]
    public function legacyTextOnlyRowStillRecoversAsTextMessage(): void
    {
        // Rows persisted before full-message persistence carry only `text`.
        $this->store->appendDiagnostic('t-1', 'message', ['sequence' => 1, 'metadata' => [], 'text' => 'legacy hello']);

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertCount(1, $page->events);
        self::assertSame('legacy hello', $page->events[0]->message?->plainText());
        self::assertSame('ctx-1', $page->events[0]->message?->contextId);
    }

    #[Test]
    public function artifactChunkFlagsSurvivePersistedRoundTrip(): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new \A2aForge\Core\Artifact('a-1', [new \A2aForge\Core\TextPart('chunk-1')]),
            sequence: 1,
            artifactAppend: true,
            artifactLastChunk: false,
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new \A2aForge\Core\Artifact('a-1', [new \A2aForge\Core\TextPart('chunk-2')]),
            sequence: 2,
            artifactAppend: true,
            artifactLastChunk: true,
        ));
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new \A2aForge\Core\Artifact('a-2', [new \A2aForge\Core\TextPart('whole')]),
            sequence: 3,
        ));

        $page = $this->store->eventsAfter('t-1', 0, 100);

        self::assertTrue($page->events[0]->artifactAppend);
        self::assertFalse($page->events[0]->artifactLastChunk);
        self::assertTrue($page->events[1]->artifactAppend);
        self::assertTrue($page->events[1]->artifactLastChunk);
        self::assertFalse($page->events[2]->artifactAppend);
        self::assertNull($page->events[2]->artifactLastChunk);
    }

    #[Test]
    public function nonBooleanArtifactChunkFlagIsLoudCorruption(): void
    {
        $this->store->appendDiagnostic('t-1', 'artifact_update', [
            'sequence' => 1,
            'metadata' => [],
            'artifact' => ['artifactId' => 'a-1', 'parts' => [['text' => 'x']]],
            'artifactAppend' => 'yes',
        ]);

        try {
            $this->store->eventsAfter('t-1', 0, 100);
            self::fail('expected corruption to surface');
        } catch (A2aError $e) {
            self::assertSame(-32006, $e->rpcCode);
            self::assertStringContainsString('non-boolean artifactAppend', $e->getMessage());
        }
    }

    #[Test]
    public function nonArrayPersistedMessageIsLoudCorruption(): void
    {
        $this->store->appendDiagnostic('t-1', 'message', [
            'sequence' => 1,
            'metadata' => [],
            'message' => 'not-an-array',
        ]);

        try {
            $this->store->eventsAfter('t-1', 0, 100);
            self::fail('expected corruption to surface');
        } catch (A2aError $e) {
            self::assertSame(-32006, $e->rpcCode);
            self::assertStringContainsString('non-array message', $e->getMessage());
        }
    }

    private function appendWorking(int $sequence): void
    {
        $this->store->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: TaskState::Working,
            sequence: $sequence,
        ));
    }
}
