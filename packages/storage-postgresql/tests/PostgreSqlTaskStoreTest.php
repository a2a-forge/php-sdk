<?php

declare(strict_types=1);

namespace A2aForge\Storage\PostgreSql\Tests;

use DateTimeImmutable;
use A2aForge\Core\A2aError;
use A2aForge\Core\Message;
use A2aForge\Core\Role;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskListQuery;
use A2aForge\Core\TaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\InvalidStateTransitionException;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use A2aForge\Storage\PostgreSql\PostgreSqlTaskStore;

use function array_column;
use function array_map;
use function dirname;
use function getenv;
use function intval;
use function json_encode;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;

/**
 * PostgreSQL integration tests for PostgreSqlTaskStore.
 *
 * These tests run against a real PostgreSQL database (Docker by default).
 * They verify functional parity with the SQLite store plus PostgreSQL-specific
 * concurrency guarantees (atomic sequence allocation, FOR UPDATE claiming,
 * MVCC isolation for concurrent readers).
 *
 * Connection is configured via environment variables:
 *   A2A_PG_HOST     (default: localhost)
 *   A2A_PG_PORT     (default: 5432)
 *   A2A_PG_DBNAME   (default: a2a_forge_test)
 *   A2A_PG_USER     (default: postgres)
 *   A2A_PG_PASSWORD (default: postgres)
 *
 * Start a test database with:
 *   docker run --rm --name a2a-pg-test -p 5432:5432 \
 *     -e POSTGRES_DB=a2a_forge_test -e POSTGRES_PASSWORD=postgres \
 *     postgres:16-alpine
 */
final class PostgreSqlTaskStoreTest extends TestCase
{
    private array $dsn;
    private string $dbName;
    private PostgreSqlTaskStore $store;

    protected function setUp(): void
    {
        $this->dsn = [
            'host'     => getenv('A2A_PG_HOST') ?: 'localhost',
            'port'     => getenv('A2A_PG_PORT') ?: '5432',
            'dbname'   => getenv('A2A_PG_DBNAME') ?: 'a2a_forge_test',
            'user'     => getenv('A2A_PG_USER') ?: 'postgres',
            'password' => getenv('A2A_PG_PASSWORD') ?: 'postgres',
        ];
        $this->dbName = $this->dsn['dbname'];

        $this->store = new PostgreSqlTaskStore($this->dsn);

        // Ensure a clean schema: drop and recreate tables so each test run
        // starts from scratch. This is safe because each CI/dev run targets
        // a dedicated test database.
        $pdo = $this->connectPdo();
        $pdo->exec('DROP TABLE IF EXISTS a2a_task_events CASCADE');
        $pdo->exec('DROP TABLE IF EXISTS a2a_tasks CASCADE');
        unset($pdo);

        // Re-construct to apply migration on the clean schema.
        $this->store = new PostgreSqlTaskStore($this->dsn);
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup of test tables.
        try {
            $pdo = $this->connectPdo();
            $pdo->exec('DROP TABLE IF EXISTS a2a_task_events CASCADE');
            $pdo->exec('DROP TABLE IF EXISTS a2a_tasks CASCADE');
            unset($pdo);
        } catch (\Throwable) {
            // Ignore cleanup failures; the test database is ephemeral.
        }
    }

    private function connectPdo(): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $this->dsn['host'],
            $this->dsn['port'],
            $this->dsn['dbname'],
        );

        return new PDO(
            $dsn,
            $this->dsn['user'] ?? null,
            $this->dsn['password'] ?? null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Insert a crafted record straight into the table, bypassing create()'s
     * Submitted + now() stamping, so tests can control state and timestamps.
     */
    private function insertRecord(TaskRecord $record): TaskRecord
    {
        // Force schema creation on the current connection first.
        $this->store->has('__probe__');

        $pdo  = $this->connectPdo();
        $stmt = $pdo->prepare(
            'INSERT INTO a2a_tasks
                (task_id, context_id, state, agent_id, input, text, error, model,
                 created_at, updated_at, worker_id, lease_expires_at, attempts,
                 cancel_requested_at, message_id, completed_at, metadata, artifacts)
             VALUES
                (:task_id, :context_id, :state, :agent_id, :input, :text, :error, :model,
                 :created_at, :updated_at, :worker_id, :lease_expires_at, :attempts,
                 :cancel_requested_at, :message_id, :completed_at, :metadata, :artifacts)',
        );
        $stmt->execute($record->toRow());
        unset($pdo);

        return $record;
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

    #[Test]
    public function storesAndRetrievesByTaskId(): void
    {
        $this->insertRecord($this->submitted('t1'));

        self::assertTrue($this->store->has('t1'));
        self::assertSame('t1', $this->store->get('t1')->taskId);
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
        $this->insertRecord($this->submitted('t1'));

        $this->expectException(A2aError::class);
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
    }

    #[Test]
    public function aTaskWrittenByOneConnectionIsVisibleToAnother(): void
    {
        $writer = new PostgreSqlTaskStore($this->dsn);
        $writer->create('t1', 'ctx', 'chat-agent', 'hi', 'msg-1');

        // A brand new connection, as a separate worker process would open.
        $reader = new PostgreSqlTaskStore($this->dsn);

        self::assertTrue($reader->has('t1'));
        self::assertSame('t1', $reader->findByMessageId('msg-1')?->taskId);
    }

    #[Test]
    public function aTaskClaimedByOneConnectionIsVisibleToAnother(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');

        $claimed = (new PostgreSqlTaskStore($this->dsn))->claimNext('worker-a', 60);

        self::assertNotNull($claimed);
        self::assertSame(TaskState::Working, $claimed->state);
        self::assertSame('worker-a', $claimed->workerId);

        // A second store object sees the claim, so the lease really is shared.
        $other = new PostgreSqlTaskStore($this->dsn);

        self::assertSame('worker-a', $other->get('t1')->workerId);
        self::assertTrue($other->heartbeat('t1', 'worker-a', 60));
        self::assertFalse($other->heartbeat('t1', 'worker-b', 60));
    }

    #[Test]
    public function onlyOneClaimerWinsTheSameTask(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');

        $first  = (new PostgreSqlTaskStore($this->dsn))->claimNext('worker-a', 60);
        $second = (new PostgreSqlTaskStore($this->dsn))->claimNext('worker-b', 60);

        self::assertNotNull($first);
        self::assertNull($second);
        self::assertSame(1, (new PostgreSqlTaskStore($this->dsn))->get('t1')->attempts);
    }

    #[Test]
    public function aLiveLeaseBlocksOtherWorkers(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        self::assertNull($this->store->claimNext('worker-b', 60));
    }

    #[Test]
    public function aWorkerNeverReclaimsItsOwnLiveTask(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        // Otherwise a worker would spin on the same task forever.
        self::assertNull($this->store->claimNext('worker-a', 60));
    }

    #[Test]
    public function anExpiredLeaseIsRecoverable(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('dead-worker', -1);

        $rescued = $this->store->claimNext('rescuer', 60);

        self::assertSame('rescuer', $rescued?->workerId);
        self::assertSame(2, $rescued?->attempts);
    }

    #[Test]
    public function transitionWalksTheStateMachineAndReleasesTheLease(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        $done = $this->store->transition('t1', TaskState::Completed, 'answer');

        self::assertSame(TaskState::Completed, $done->state);
        self::assertSame('answer', $done->text);
        self::assertNull($done->workerId);
        self::assertNull($done->leaseExpiresAt);
    }

    #[Test]
    public function anIllegalTransitionIsRejectedAndLeavesTheRowUnchanged(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);
        $this->store->transition('t1', TaskState::Completed, 'answer');

        try {
            $this->store->transition('t1', TaskState::Working);
            self::fail('expected the state machine to reject the transition');
        } catch (InvalidStateTransitionException) {
            // expected
        }

        self::assertSame(TaskState::Completed, $this->store->get('t1')->state);
    }

    #[Test]
    public function eventsArePersistedSeparatelyAndReloadWithTheTask(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, metadata: ['n' => 1]));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message, metadata: ['name' => 'search']));

        $reloaded = (new PostgreSqlTaskStore($this->dsn))->get('t1')->history;

        self::assertCount(2, $reloaded);
        self::assertSame('working', $reloaded[0]['type']);
        self::assertSame(['n' => 1], $reloaded[0]['data']['metadata'] ?? null);
        self::assertSame('message', $reloaded[1]['type']);
    }

    #[Test]
    public function diagnosticEventsPersistRawTypeAndData(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->appendEvent('t1', new ExecutionEvent(
            't1',
            'ctx',
            ExecutionEventType::Diagnostic,
            metadata: ['raw_type' => 'checkpoint', 'data' => ['cycle' => 2, 'response_text' => 'half']],
        ));

        $history = (new PostgreSqlTaskStore($this->dsn))->history('t1');

        self::assertSame('checkpoint', $history[0]['type']);
        self::assertSame(['cycle' => 2, 'response_text' => 'half'], $history[0]['data']);
    }

    #[Test]
    public function historyOrderIsAppendOrderNotSinkSequence(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message, sequence: 5));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, sequence: 3));

        $history = (new PostgreSqlTaskStore($this->dsn))->history('t1');

        self::assertSame(['message', 'working'], array_column($history, 'type'));
    }

    #[Test]
    public function recordSnapshotIsImmutableAgainstLaterAppends(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working));

        $snapshot = $this->store->get('t1');
        self::assertCount(1, $snapshot->history);

        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message));

        self::assertCount(1, $snapshot->history);
        self::assertCount(2, $this->store->get('t1')->history);
    }

    #[Test]
    public function diagnosticEntriesAreVisibleInHistory(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->appendDiagnostic('t1', 'state_unmapped', ['native_state' => 'TASK_STATE_UNSPECIFIED']);

        $history = (new PostgreSqlTaskStore($this->dsn))->history('t1');

        self::assertSame(['state_unmapped'], array_column($history, 'type'));
        self::assertSame('TASK_STATE_UNSPECIFIED', $history[0]['data']['native_state'] ?? null);
    }

    #[Test]
    public function requestCancelWritesNoHistoryEntry(): void
    {
        $this->insertRecord($this->submitted('t1'));

        $store = new PostgreSqlTaskStore($this->dsn);
        $store->requestCancel('t1');

        self::assertSame([], $store->history('t1'));
        self::assertSame(TaskState::Canceled, $store->get('t1')->state);
    }

    #[Test]
    public function cancelingAnUnclaimedTaskIsImmediate(): void
    {
        $this->insertRecord($this->submitted('t1'));

        self::assertSame(TaskState::Canceled, $this->store->requestCancel('t1')->state);
        self::assertTrue($this->store->isCancelRequested('t1'));
    }

    #[Test]
    public function cancelingARunningTaskOnlyFlagsIt(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        self::assertSame(TaskState::Working, $this->store->requestCancel('t1')->state);
        self::assertTrue($this->store->isCancelRequested('t1'));

        // The worker's own transition is what makes it terminal.
        self::assertSame(TaskState::Canceled, $this->store->transition('t1', TaskState::Canceled)->state);
    }

    #[Test]
    public function cancelingATerminalTaskIsRejected(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->requestCancel('t1');

        $this->expectExceptionMessage('cannot be canceled');
        $this->store->requestCancel('t1');
    }

    #[Test]
    public function messageIdIsIdempotentAndUnique(): void
    {
        self::assertNull($this->store->findByMessageId('m1'));

        $this->insertRecord($this->submitted('t1', 'm1'));
        $this->insertRecord($this->submitted('t2'));

        self::assertSame('t1', $this->store->findByMessageId('m1')?->taskId);

        $this->expectExceptionMessage('already been submitted');
        $this->store->create('t3', 'ctx', 'chat-agent', 'hi', 'm1');
    }

    #[Test]
    public function aTaskWithoutAMessageIdDoesNotCollide(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->insertRecord($this->submitted('t2'));

        self::assertCount(2, $this->store->all());
        self::assertNull($this->store->findByMessageId(''));
    }

    #[Test]
    public function allCanBeLimitedAndPaged(): void
    {
        $this->insertRecord($this->submitted('t1', createdAt: '2026-01-01T00:00:00.000000+00:00'));
        $this->insertRecord($this->submitted('t2', createdAt: '2026-01-01T00:00:01.000000+00:00'));
        $this->insertRecord($this->submitted('t3', createdAt: '2026-01-01T00:00:02.000000+00:00'));

        self::assertSame('t1', $this->store->all(1)[0]->taskId);

        $page = $this->store->all(50, '2026-01-01T00:00:00.000000+00:00');

        self::assertSame(['t2', 't3'], array_map(
            static fn (TaskRecord $r): string => $r->taskId,
            $page,
        ));
    }

    #[Test]
    public function aTerminalTaskIsNotReclaimable(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);
        $this->store->transition('t1', TaskState::Completed, 'done');

        self::assertNull($this->store->claimNext('worker-b', 60));
    }

    #[Test]
    public function aWorkingTaskWithResumeMetadataAndExpiredLeaseIsClaimableWithMetadataPreserved(): void
    {
        // Create a Submitted task carrying Coordinator resume metadata.
        $this->store->create('t-coord', 'ctx-1', 'coordinator', 'Research quantum computing', null, [
            'resume_messages' => [
                ['role' => 'user', 'content' => 'Research quantum computing'],
                [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'delegate.to.agent', 'arguments' => []]]],
                ],
                ['role' => 'tool', 'content' => json_encode(['result' => ['still_running' => true]]), 'tool_call_id' => 'call_1'],
            ],
            'delegation_id' => 'delegation-1',
            'agent_id'      => 'researcher',
        ]);

        // A dead worker claims it with an expired lease: state → Working, lease in the past.
        self::assertNotNull($this->store->claimNext('dead-worker', -1));

        // Another worker must be able to reclaim it because the lease expired,
        // and the resume metadata must survive the claim.
        $claimed = $this->store->claimNext('rescuer', 60);

        self::assertNotNull($claimed);
        self::assertSame('rescuer', $claimed->workerId);
        self::assertSame(TaskState::Working, $claimed->state);
        self::assertSame(2, $claimed->attempts);
        self::assertArrayHasKey('resume_messages', $claimed->metadata);
        self::assertArrayHasKey('delegation_id', $claimed->metadata);
        self::assertArrayHasKey('agent_id', $claimed->metadata);
        self::assertSame('delegation-1', $claimed->metadata['delegation_id']);
        self::assertSame('researcher', $claimed->metadata['agent_id']);
    }

    #[Test]
    public function aWorkingTaskWithValidLeaseIsNotReclaimable(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->claimNext('worker-a', 60);

        self::assertNull($this->store->claimNext('worker-b', 60));
        self::assertNull($this->store->claimNext('worker-a', 60));
    }

    #[Test]
    public function saveResultStoresAndAdvances(): void
    {
        $created = $this->store->saveResult(
            new ExecutionResult(
                't1',
                'ctx',
                TaskState::Completed,
                messages: [new Message('m1', Role::Agent, [['text' => 'text']], 'ctx')],
            ),
            'chat-agent',
        );

        self::assertSame(TaskState::Completed, $created->state);
        self::assertSame('text', $created->text);

        $this->insertRecord($this->submitted('t2'));
        $advanced = $this->store->saveResult(new ExecutionResult(
            't2',
            'ctx',
            TaskState::Completed,
            messages: [new Message('m2', Role::Agent, [['text' => 'two']], 'ctx')],
        ), 'chat-agent');

        // submitted -> working -> completed
        self::assertSame(TaskState::Completed, $advanced->state);
    }

    #[Test]
    public function saveResultOnTerminalTaskReturnsUnchanged(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->transition('t1', TaskState::Working);
        $this->store->transition('t1', TaskState::Completed, 'done');

        $result = $this->store->saveResult(
            new ExecutionResult('t1', 'ctx', TaskState::Failed, error: A2aError::internalError('boom')),
            'chat-agent',
        );

        self::assertSame(TaskState::Completed, $result->state);
    }

    #[Test]
    public function purgingRemovesTerminalTasksPastTheRetentionWindow(): void
    {
        $this->insertRecord($this->finished('old-completed', $this->daysAgo(40)));
        $this->insertRecord($this->finished('old-failed', $this->daysAgo(40), TaskState::Failed));
        $this->insertRecord($this->finished('old-canceled', $this->daysAgo(40), TaskState::Canceled));

        self::assertSame(3, $this->store->purgeExpiredTerminalTasks(30));

        self::assertFalse($this->store->has('old-completed'));
        self::assertFalse($this->store->has('old-failed'));
        self::assertFalse($this->store->has('old-canceled'));
    }

    #[Test]
    public function purgingKeepsTerminalTasksStillInsideTheRetentionWindow(): void
    {
        $this->insertRecord($this->finished('recent', $this->daysAgo(3)));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));

        self::assertTrue($this->store->has('recent'));
    }

    #[Test]
    public function purgingNeverRemovesAnActiveTaskHoweverOldItIs(): void
    {
        $this->insertRecord($this->working('long-running', $this->daysAgo(90)));
        $this->insertRecord($this->submitted('never-claimed', createdAt: $this->daysAgo(90)));
        $this->insertRecord($this->working('awaiting-input', $this->daysAgo(90), TaskState::InputRequired));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(1));

        self::assertTrue($this->store->has('long-running'));
        self::assertTrue($this->store->has('never-claimed'));
        self::assertTrue($this->store->has('awaiting-input'));
    }

    #[Test]
    public function purgingMeasuresFromCompletionTimeNotSubmissionTime(): void
    {
        $this->insertRecord($this->finished('ran-forever', $this->daysAgo(0), createdAt: $this->daysAgo(120)));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));

        self::assertTrue($this->store->has('ran-forever'));
    }

    #[Test]
    public function purgingAlsoRemovesTheEventsOfTheTasksItRemoves(): void
    {
        // Insert a finished task aged past the retention window, directly.
        $this->insertRecord($this->finished('with-events', $this->daysAgo(40)));
        $this->store->appendEvent(
            'with-events',
            new ExecutionEvent('with-events', 'ctx', ExecutionEventType::Completed, state: TaskState::Completed),
        );

        $pdo = $this->connectPdo();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM a2a_task_events WHERE task_id = :task_id');
        $stmt->execute(['task_id' => 'with-events']);
        self::assertSame(1, (int) $stmt->fetchColumn());
        unset($pdo);

        self::assertSame(1, $this->store->purgeExpiredTerminalTasks(30));

        // An orphaned event would be a row no task can ever explain.
        $pdo = $this->connectPdo();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM a2a_task_events WHERE task_id = :task_id');
        $stmt->execute(['task_id' => 'with-events']);
        self::assertSame(0, (int) $stmt->fetchColumn());
        unset($pdo);
    }

    #[Test]
    public function purgingKeepsTheEventsOfTasksItKeeps(): void
    {
        $this->insertRecord($this->finished('survivor', $this->daysAgo(2)));
        $this->store->appendEvent(
            'survivor',
            new ExecutionEvent('survivor', 'ctx', ExecutionEventType::Completed, state: TaskState::Completed),
        );

        $this->store->purgeExpiredTerminalTasks(30);

        self::assertTrue($this->store->has('survivor'));
        self::assertCount(1, $this->store->history('survivor'));
    }

    #[Test]
    public function purgingIsSafeToRunRepeatedly(): void
    {
        $this->insertRecord($this->finished('a', $this->daysAgo(40)));
        $this->insertRecord($this->finished('b', $this->daysAgo(41)));

        self::assertSame(2, $this->store->purgeExpiredTerminalTasks(30));
        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));
        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(30));

        // A task created after the first pass is still subject to the policy.
        $this->insertRecord($this->finished('c', $this->daysAgo(40)));

        self::assertSame(1, $this->store->purgeExpiredTerminalTasks(30));
    }

    #[Test]
    public function purgingClampsANonPositiveRetentionWindowInsteadOfDeletingEverything(): void
    {
        $this->insertRecord($this->finished('just-finished', TaskRecord::now()));

        self::assertSame(0, $this->store->purgeExpiredTerminalTasks(0));

        self::assertTrue($this->store->has('just-finished'));
    }

    #[Test]
    public function aTerminalTaskStampsItsCompletionTime(): void
    {
        $this->insertRecord($this->submitted('stamped'));

        self::assertNull($this->store->get('stamped')->completedAt);

        // submitted -> completed is not a legal direct edge; the normal path
        // goes through working, which is what a real run does.
        $this->store->transition('stamped', TaskState::Working);

        self::assertNull($this->store->get('stamped')->completedAt);

        $done = $this->store->transition('stamped', TaskState::Completed, 'ok');

        self::assertNotNull($done->completedAt);
        self::assertSame($done->completedAt, $this->store->get('stamped')->completedAt);
    }

    /* =====================================================================
     * Cursor-based event read tests (TaskEventCursorReaderInterface, S0/G3)
     * ===================================================================== */

    #[Test]
    public function eventsAfterReturnsEventsInAscendingDatabaseSequence(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, sequence: 1));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message, sequence: 2));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Completed, sequence: 3, state: TaskState::Completed));

        $page = $this->store->eventsAfter('t1', 0, 10);

        self::assertCount(3, $page->events);
        self::assertSame('working', $page->events[0]->type->value);
        self::assertSame('message', $page->events[1]->type->value);
        self::assertSame('completed', $page->events[2]->type->value);
        self::assertSame(3, $page->databaseCursor);
    }

    #[Test]
    public function eventsAfterSkipsDiagnosticRowsButAdvancesCursorPastThem(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working));
        $this->store->appendDiagnostic('t1', 'checkpoint', ['cycle' => 1]);
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Completed, state: TaskState::Completed));

        // Page 1: limit 1 returns the working event (seq 1), cursor = 1.
        $page1 = $this->store->eventsAfter('t1', 0, 1);
        self::assertCount(1, $page1->events);
        self::assertSame('working', $page1->events[0]->type->value);
        self::assertSame(1, $page1->databaseCursor);

        // Page 2: from cursor 1 examines seq 2 (diagnostic, skipped) and seq 3 (completed).
        $page2 = $this->store->eventsAfter('t1', 1, 10);
        self::assertCount(1, $page2->events);
        self::assertSame('completed', $page2->events[0]->type->value);
        self::assertSame(3, $page2->databaseCursor);
    }

    #[Test]
    public function eventsAfterReturnsEmptyPageWhenNoMoreEvents(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working));

        $page = $this->store->eventsAfter('t1', 1, 10);

        self::assertCount(0, $page->events);
        self::assertSame(1, $page->databaseCursor);
    }

    #[Test]
    public function snapshotWithCursorReturnsRecordAndLatestSequence(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Completed, state: TaskState::Completed));

        $snapshot = $this->store->snapshotWithCursor('t1');

        self::assertSame('t1', $snapshot->task->taskId);
        // appendEvent() persists history but does not change task state;
        // state is Submitted from create().
        self::assertSame(TaskState::Submitted, $snapshot->task->state);
        self::assertSame(2, $snapshot->databaseCursor);
    }

    #[Test]
    public function snapshotWithCursorReturnsZeroForTaskWithNoHistory(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');

        $snapshot = $this->store->snapshotWithCursor('t1');

        self::assertSame(0, $snapshot->databaseCursor);
    }

    #[Test]
    public function snapshotAndEventsAfterAreConsistent(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working));
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Completed, state: TaskState::Completed));

        $snapshot = $this->store->snapshotWithCursor('t1');
        self::assertSame(2, $snapshot->databaseCursor);

        // eventsAfter from the snapshot cursor returns nothing new.
        $page = $this->store->eventsAfter('t1', $snapshot->databaseCursor, 10);
        self::assertCount(0, $page->events);
    }

    #[Test]
    public function eventsAfterThrowsOnUnknownTask(): void
    {
        $this->expectException(A2aError::class);
        $this->store->eventsAfter('nope', 0, 10);
    }

    #[Test]
    public function eventsAfterValidatesCursorAndLimit(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');

        $this->expectException(\InvalidArgumentException::class);
        $this->store->eventsAfter('t1', -1, 10);

        $this->expectException(\InvalidArgumentException::class);
        $this->store->eventsAfter('t1', 0, 0);
    }

    /* =====================================================================
     * ListTasks tests (TaskListStoreInterface)
     * ===================================================================== */

    #[Test]
    public function listTasksReturnsNewestFirstAndPaginatesByCursor(): void
    {
        $this->insertRecord($this->listed('t1', '2026-01-01T00:00:00.000000+00:00'));
        $this->insertRecord($this->listed('t2', '2026-01-01T00:00:02.000000+00:00'));
        $this->insertRecord($this->listed('t3', '2026-01-01T00:00:01.000000+00:00'));

        $first = $this->store->listTasks(TaskListQuery::fromParams(['page_size' => 2]));

        self::assertSame(['t2', 't3'], array_map(static fn (TaskRecord $record): string => $record->taskId, $first->tasks));
        self::assertSame(3, $first->totalSize);
        self::assertSame(2, $first->pageSize);
        self::assertNotSame('', $first->nextPageToken);

        $second = $this->store->listTasks(TaskListQuery::fromParams([
            'page_size'  => 2,
            'page_token' => $first->nextPageToken,
        ]));

        self::assertSame(['t1'], array_map(static fn (TaskRecord $record): string => $record->taskId, $second->tasks));
        self::assertSame('', $second->nextPageToken);
        self::assertSame(3, $second->totalSize);
    }

    #[Test]
    public function listTasksFiltersByContextStatusAndTimestamp(): void
    {
        $this->insertRecord($this->listed('t1', '2026-01-01T00:00:03.000000+00:00', 'ctx-a', TaskState::Completed));
        $this->insertRecord($this->listed('t2', '2026-01-01T00:00:02.000000+00:00', 'ctx-b', TaskState::Working));
        $this->insertRecord($this->listed('t3', '2026-01-01T00:00:01.000000+00:00', 'ctx-a', TaskState::Completed));

        $page = $this->store->listTasks(TaskListQuery::fromParams([
            'context_id'             => 'ctx-a',
            'status'                 => 'TASK_STATE_COMPLETED',
            'status_timestamp_after' => '2026-01-01T00:00:02Z',
        ]));

        self::assertSame(['t1'], array_map(static fn (TaskRecord $record): string => $record->taskId, $page->tasks));
        self::assertSame(1, $page->totalSize);
    }

    #[Test]
    public function listTasksRejectsAnInvalidCursor(): void
    {
        $this->expectException(A2aError::class);

        $this->store->listTasks(TaskListQuery::fromParams(['page_token' => 'not-a-cursor']));
    }

    #[Test]
    public function listTasksIncludesArtifactsWhenRequested(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
        $this->store->saveResult(
            new ExecutionResult(
                't1',
                'ctx',
                TaskState::Completed,
                artifacts: [],
            ),
            'chat-agent',
        );

        $page = $this->store->listTasks(TaskListQuery::fromParams([
            'include_artifacts' => true,
        ]));

        self::assertSame(1, $page->totalSize);
        self::assertCount(1, $page->tasks);
    }

    /* =====================================================================
     * Concurrency tests (PostgreSQL-specific guarantees)
     * ===================================================================== */

    #[Test]
    public function concurrentAppendsProduceGapFreeSequences(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');

        // Two stores (simulating two workers) append to the same task.
        $storeA = new PostgreSqlTaskStore($this->dsn);
        $storeB = new PostgreSqlTaskStore($this->dsn);

        $storeA->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working, sequence: 10));
        $storeB->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Message, sequence: 20));
        $storeA->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Completed, sequence: 30, state: TaskState::Completed));

        $history = $this->store->history('t1');
        self::assertCount(3, $history);

        // Database sequences are 1, 2, 3 (gap-free) regardless of append order.
        $pdo = $this->connectPdo();
        $stmt = $pdo->query("SELECT seq FROM a2a_task_events WHERE task_id = 't1' ORDER BY seq ASC");
        /** @var list<array{0: string}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        unset($pdo);

        self::assertSame([1, 2, 3], $rows);
    }

    #[Test]
    public function concurrentClaimsFromMultipleWorkersResultInExactlyOneClaim(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');

        $claims = [];
        foreach (['worker-a', 'worker-b', 'worker-c', 'worker-d'] as $workerId) {
            $claims[] = (new PostgreSqlTaskStore($this->dsn))->claimNext($workerId, 60);
        }

        $claimed = array_filter($claims, static fn ($c): bool => $c !== null);
        self::assertCount(1, $claimed, 'Exactly one worker should claim the task');
        self::assertSame(1, $this->store->get('t1')->attempts);
    }

    #[Test]
    public function concurrentReadersSeeConsistentSnapshot(): void
    {
        $this->store->create('t1', 'ctx', 'chat-agent', 'hi');
        $this->store->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Working));

        $snapshot = $this->store->snapshotWithCursor('t1');
        self::assertSame(1, $snapshot->databaseCursor);

        // A concurrent append from another connection.
        (new PostgreSqlTaskStore($this->dsn))->appendEvent('t1', new ExecutionEvent('t1', 'ctx', ExecutionEventType::Completed, state: TaskState::Completed));

        // The original snapshot still reports cursor 1; eventsAfter from it
        // sees the newly appended event.
        $page = $this->store->eventsAfter('t1', 1, 10);
        self::assertCount(1, $page->events);
        self::assertSame('completed', $page->events[0]->type->value);
    }

    /* =====================================================================
     * Transaction rollback tests
     * ===================================================================== */

    #[Test]
    public function failedTransitionRollsBackAndLeavesRowUnchanged(): void
    {
        $this->insertRecord($this->submitted('t1'));
        $this->store->transition('t1', TaskState::Working);
        $this->store->transition('t1', TaskState::Completed, 'done');

        // Force an exception inside a transition: transition to an illegal state.
        try {
            $this->store->transition('t1', TaskState::Working); // illegal: completed -> working
            self::fail('expected InvalidStateTransitionException');
        } catch (InvalidStateTransitionException) {
            // expected; the transaction is rolled back
        }

        self::assertSame(TaskState::Completed, $this->store->get('t1')->state);
    }

    /* =====================================================================
     * Helpers
     * ===================================================================== */

    private function daysAgo(int $days): string
    {
        return (new DateTimeImmutable())->modify(sprintf('-%d days', $days))->format(TaskRecord::FORMAT);
    }

    private function finished(
        string $taskId,
        string $completedAt,
        TaskState $state = TaskState::Completed,
        string $createdAt = '',
    ): TaskRecord {
        return new TaskRecord(
            $taskId,
            'ctx',
            $state,
            'chat-agent',
            'hi',
            createdAt: $createdAt,
            completedAt: $completedAt,
        );
    }

    private function working(
        string $taskId,
        string $createdAt,
        TaskState $state = TaskState::Working,
    ): TaskRecord {
        return new TaskRecord(
            $taskId,
            'ctx',
            $state,
            'chat-agent',
            'hi',
            createdAt: $createdAt,
        );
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
}
