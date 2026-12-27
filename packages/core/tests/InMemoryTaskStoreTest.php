<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use DateTimeImmutable;
use A2aForge\Core\A2aError;
use A2aForge\Core\Message;
use A2aForge\Core\Role;
use A2aForge\Core\TextPart;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskListQuery;
use A2aForge\Core\InMemoryTaskStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function array_map;
use function sprintf;

final class InMemoryTaskStoreTest extends TestCase
{
    private InMemoryTaskStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryTaskStore();
    }

    private function submitted(
        string $taskId,
        ?string $messageId = null,
        string $createdAt = '',
    ): TaskRecord {
        return new TaskRecord(
            $taskId,
            'ctx',
            TaskState::Submitted,
            'chat-agent',
            'hi',
            createdAt: $createdAt,
            messageId: $messageId,
        );
    }

    /**
     * Insert a crafted record directly, bypassing create()'s Submitted +
     * now() stamping, so tests can control state and timestamps. The store
     * hands out the stored instances, so the crafted values are what reads
     * see.
     */
    private function seed(TaskRecord $record): TaskRecord
    {
        $property = new ReflectionProperty(InMemoryTaskStore::class, 'tasks');
        /** @var array<string, TaskRecord> $tasks */
        $tasks              = $property->getValue($this->store);
        $tasks[$record->taskId] = $record;
        $property->setValue($this->store, $tasks);

        return $record;
    }

    #[Test]
    public function storesAndRetrievesByTaskId(): void
    {
        $this->seed($this->submitted('t1'));

        self::assertTrue($this->store->has('t1'));
        self::assertSame('t1', $this->store->get('t1')->taskId);
        self::assertSame(TaskState::Submitted, $this->store->get('t1')->state);
    }

    #[Test]
    public function unknownTaskReportsNotFound(): void
    {
        self::assertFalse($this->store->has('nope'));

        $this->expectException(A2aError::class);
        $this->expectExceptionMessage('nope');
        $this->store->get('nope');
    }

    #[Test]
    public function creatingTheSameTaskIdTwiceIsRejected(): void
    {
        $this->seed($this->submitted('t1'));

        $this->expectException(A2aError::class);
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
    }

    #[Test]
    public function allReturnsAList(): void
    {
        self::assertSame([], $this->store->all());

        $this->seed($this->submitted('t1'));
        $this->seed($this->submitted('t2'));

        self::assertCount(2, $this->store->all());
    }

    #[Test]
    public function allCanBeLimitedAndPagedByCreationTime(): void
    {
        // The cursor is the creation timestamp, so a page boundary is only
        // well defined when timestamps are distinct. Records created in the same
        // microsecond share one; pass explicit values here rather than depending
        // on how fast the loop runs.
        $this->seed($this->submitted('t1', createdAt: '2026-01-01T00:00:00.000000+00:00'));
        $this->seed($this->submitted('t2', createdAt: '2026-01-01T00:00:01.000000+00:00'));
        $this->seed($this->submitted('t3', createdAt: '2026-01-01T00:00:02.000000+00:00'));

        self::assertCount(1, $this->store->all(1));
        self::assertSame('t1', $this->store->all(1)[0]->taskId);

        $after = $this->store->get('t1')->createdAt;
        $page  = $this->store->all(50, $after);

        self::assertCount(2, $page);
        self::assertSame(['t2', 't3'], array_map(
            static fn (TaskRecord $r): string => $r->taskId,
            $page,
        ));
    }

    #[Test]
    public function transitionWalksTheStateMachine(): void
    {
        $this->seed($this->submitted('t1'));

        $working = $this->store->transition('t1', TaskState::Working);
        self::assertSame(TaskState::Working, $working->state);

        $done = $this->store->transition('t1', TaskState::Completed, 'answer');
        self::assertSame(TaskState::Completed, $done->state);
        self::assertSame('answer', $done->text);
    }

    #[Test]
    public function anIllegalTransitionIsRejected(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->transition('t1', TaskState::Working);
        $this->store->transition('t1', TaskState::Completed);

        $this->expectExceptionMessage('TASK_STATE_COMPLETED');
        $this->store->transition('t1', TaskState::Working);
    }

    #[Test]
    public function eventsAccumulateOnTheRecord(): void
    {
        $this->seed($this->submitted('t1'));

        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, metadata: ['n' => 1]));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, metadata: ['n' => 2]));

        $history = $this->store->get('t1')->history;

        self::assertCount(2, $history);
        self::assertSame('working', $history[0]['type']);
        self::assertSame(['n' => 2], $history[1]['data']['metadata'] ?? null);
    }

    #[Test]
    public function diagnosticEventsPersistRawTypeAndData(): void
    {
        $this->seed($this->submitted('t1'));

        $this->store->appendEvent('t1', new ExecutionEvent(
            't1',
            'ctx',
            ExecutionEventType::Diagnostic,
            metadata: ['raw_type' => 'checkpoint', 'data' => ['cycle' => 2]],
        ));

        $history = $this->store->history('t1');

        self::assertSame('checkpoint', $history[0]['type']);
        self::assertSame(['cycle' => 2], $history[0]['data']);
    }

    #[Test]
    public function messageIdIsTheIdempotencyKey(): void
    {
        self::assertNull($this->store->findByMessageId('m1'));

        $this->seed($this->submitted('t1', 'm1'));

        self::assertSame('t1', $this->store->findByMessageId('m1')?->taskId);
    }

    #[Test]
    public function cancelingAnUnclaimedTaskIsImmediate(): void
    {
        $this->seed($this->submitted('t1'));

        $record = $this->store->requestCancel('t1');

        self::assertSame(TaskState::Canceled, $record->state);
        self::assertTrue($this->store->isCancelRequested('t1'));
    }

    #[Test]
    public function cancelingARunningTaskOnlyFlagsIt(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->claimNext('w1');

        $record = $this->store->requestCancel('t1');

        // The worker may be mid-execution; the terminal transition is its job.
        self::assertSame(TaskState::Working, $record->state);
        self::assertTrue($this->store->isCancelRequested('t1'));
    }

    #[Test]
    public function cancelingATerminalTaskIsRejected(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->requestCancel('t1');

        $this->expectExceptionMessage('cannot be canceled');
        $this->store->requestCancel('t1');
    }

    #[Test]
    public function claimTakesTheOldestRunnableTask(): void
    {
        $this->seed($this->submitted('t1'));
        $this->seed($this->submitted('t2'));

        self::assertSame('t1', $this->store->claimNext('w1')?->taskId);
        self::assertSame('t2', $this->store->claimNext('w1')?->taskId);
        self::assertNull($this->store->claimNext('w1'));
    }

    #[Test]
    public function claimCountsAttemptsAndTakesTheLease(): void
    {
        $this->seed($this->submitted('t1'));

        $claimed = $this->store->claimNext('w1', 60);

        self::assertSame(1, $claimed?->attempts);
        self::assertSame('w1', $claimed?->workerId);
        self::assertSame(TaskState::Working, $claimed?->state);
        self::assertNotNull($claimed?->leaseExpiresAt);
    }

    #[Test]
    public function aLiveLeaseBlocksOtherWorkers(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->claimNext('w1', 60);

        self::assertNull($this->store->claimNext('w2', 60));
    }

    #[Test]
    public function anExpiredLeaseIsRecoverable(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->claimNext('dead-worker', -1);

        $rescued = $this->store->claimNext('rescuer', 60);

        self::assertSame('rescuer', $rescued?->workerId);
        self::assertSame(2, $rescued?->attempts);
    }

    #[Test]
    public function onlyTheLeaseHolderCanHeartbeat(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->claimNext('w1', 60);

        self::assertTrue($this->store->heartbeat('t1', 'w1', 60));
        self::assertFalse($this->store->heartbeat('t1', 'w2', 60));
    }

    #[Test]
    public function aTerminalTaskIsNotReclaimable(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->claimNext('w1', 60);
        $this->store->transition('t1', TaskState::Completed, 'done');

        self::assertNull($this->store->claimNext('w2', 60));
    }

    #[Test]
    public function reachingATerminalStateReleasesTheLease(): void
    {
        $this->seed($this->submitted('t1'));
        $this->store->claimNext('w1', 60);
        $this->store->transition('t1', TaskState::Completed, 'done');

        $record = $this->store->get('t1');

        self::assertNull($record->workerId);
        self::assertNull($record->leaseExpiresAt);
    }

    #[Test]
    public function saveResultStoresASynchronousRun(): void
    {
        $result = new ExecutionResult(
            't1',
            'ctx',
            TaskState::Completed,
            messages: [new Message('m1', Role::Agent, [new TextPart('text')], 'ctx')],
        );

        $record = $this->store->saveResult($result, 'chat-agent');

        self::assertSame('t1', $record->taskId);
        self::assertSame(TaskState::Completed, $record->state);
        self::assertSame('text', $record->text);
    }

    #[Test]
    public function saveResultAdvancesAnExistingTaskThroughTheStateMachine(): void
    {
        $this->seed($this->submitted('t1'));

        $record = $this->store->saveResult(new ExecutionResult(
            't1',
            'ctx',
            TaskState::Completed,
            messages: [new Message('m1', Role::Agent, [new TextPart('text')], 'ctx')],
        ), 'chat-agent');

        self::assertSame(TaskState::Completed, $record->state);
        self::assertSame('text', $record->text);
    }

    #[Test]
    public function purgingRemovesExpiredTerminalTasksAndKeepsTheRest(): void
    {
        $this->seed($this->finished('old', $this->daysAgo(40)));
        $this->seed($this->finished('old-failed', $this->daysAgo(40), TaskState::Failed));
        $this->seed($this->finished('old-canceled', $this->daysAgo(40), TaskState::Canceled));
        $this->seed($this->finished('recent', $this->daysAgo(2)));
        $this->seed($this->active('running', $this->daysAgo(200)));

        self::assertSame(3, $this->store->purgeExpiredTerminalTasks(30));

        self::assertFalse($this->store->has('old'));
        self::assertFalse($this->store->has('old-failed'));
        self::assertFalse($this->store->has('old-canceled'));
        self::assertTrue($this->store->has('recent'));
        self::assertTrue($this->store->has('running'));
    }

    #[Test]
    public function purgingDropsTheHistoryOfTheTasksItRemoves(): void
    {
        $this->seed($this->finished('gone', $this->daysAgo(40)));
        $this->store->appendEvent('gone', new ExecutionEvent('gone', 'ctx', ExecutionEventType::Completed, state: TaskState::Completed));

        self::assertSame(1, $this->store->purgeExpiredTerminalTasks(30));

        self::assertFalse($this->store->has('gone'));
    }

    #[Test]
    public function purgingIsSafeToRunRepeatedly(): void
    {
        $this->seed($this->finished('a', $this->daysAgo(40)));

        self::assertSame(1, $this->store->purgeExpiredTerminalTasks(30));
        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));
    }

    #[Test]
    public function aTerminalTaskStampsItsCompletionTime(): void
    {
        $this->seed($this->submitted('stamped'));

        self::assertNull($this->store->get('stamped')->completedAt);

        $this->store->transition('stamped', TaskState::Working);

        self::assertNull($this->store->get('stamped')->completedAt);

        $done = $this->store->transition('stamped', TaskState::Completed, 'ok');

        self::assertNotNull($done->completedAt);
    }

    #[Test]
    public function listTasksReturnsNewestFirstAndPaginatesByCursor(): void
    {
        $this->seed($this->listed('t1', '2026-01-01T00:00:00.000000+00:00'));
        $this->seed($this->listed('t2', '2026-01-01T00:00:02.000000+00:00'));
        $this->seed($this->listed('t3', '2026-01-01T00:00:01.000000+00:00'));

        $first = $this->store->listTasks(TaskListQuery::fromParams(['page_size' => 2]));

        self::assertSame(['t2', 't3'], $this->ids($first->tasks));
        self::assertSame(3, $first->totalSize);
        self::assertSame(2, $first->pageSize);
        self::assertNotSame('', $first->nextPageToken);

        $second = $this->store->listTasks(TaskListQuery::fromParams([
            'page_size'  => 2,
            'page_token' => $first->nextPageToken,
        ]));

        self::assertSame(['t1'], $this->ids($second->tasks));
        self::assertSame('', $second->nextPageToken);
        self::assertSame(3, $second->totalSize);
    }

    #[Test]
    public function listTasksFiltersByContextStatusAndTimestamp(): void
    {
        $this->seed($this->listed('t1', '2026-01-01T00:00:03.000000+00:00', 'ctx-a', TaskState::Completed));
        $this->seed($this->listed('t2', '2026-01-01T00:00:02.000000+00:00', 'ctx-b', TaskState::Working));
        $this->seed($this->listed('t3', '2026-01-01T00:00:01.000000+00:00', 'ctx-a', TaskState::Completed));

        $page = $this->store->listTasks(TaskListQuery::fromParams([
            'context_id'               => 'ctx-a',
            'status'                   => 'TASK_STATE_COMPLETED',
            'status_timestamp_after'   => '2026-01-01T00:00:02Z',
        ]));

        self::assertSame(['t1'], $this->ids($page->tasks));
        self::assertSame(1, $page->totalSize);
    }

    #[Test]
    public function listTasksRejectsAnInvalidCursor(): void
    {
        $this->expectException(A2aError::class);

        $this->store->listTasks(TaskListQuery::fromParams(['page_token' => 'not-a-cursor']));
    }

    /**
     * @return list<string>
     */
    private function ids(array $tasks): array
    {
        return array_map(static fn (TaskRecord $record): string => $record->taskId, $tasks);
    }

    private function listed(
        string $taskId,
        string $updatedAt,
        string $contextId = 'ctx',
        TaskState $state = TaskState::Completed,
    ): TaskRecord {
        return new TaskRecord(
            $taskId,
            $contextId,
            $state,
            'chat-agent',
            'hi',
            updatedAt: $updatedAt,
        );
    }

    private function daysAgo(int $days): string
    {
        return (new DateTimeImmutable())->modify(sprintf('-%d days', $days))->format(TaskRecord::FORMAT);
    }

    private function finished(
        string $taskId,
        string $completedAt,
        TaskState $state = TaskState::Completed,
    ): TaskRecord {
        return new TaskRecord($taskId, 'ctx', $state, 'chat-agent', 'hi', completedAt: $completedAt);
    }

    private function active(string $taskId, string $createdAt): TaskRecord
    {
        return new TaskRecord(
            $taskId,
            'ctx',
            TaskState::Working,
            'chat-agent',
            'hi',
            createdAt: $createdAt,
        );
    }
}
