<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\AgentMismatchException;
use A2aForge\Core\A2aError;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\ListenerFailureHandlerInterface;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskLifecycleListener;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskStoreInterface;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

use function array_map;

/**
 * E2 §2/§2.1/§2.2/§3/§9 service contract: result table + diagnostics,
 * cancellation checkpoints, synchronous-run bring-to-shape and
 * idempotency, the routing guard, and guarded listener notification.
 */
final class ExecutionLifecycleContractTest extends TestCase
{
    private InMemoryTaskStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryTaskStore();
    }

    #[Test]
    public function foreignAgentRecordIsRefusedWithoutWritesOrExecution(): void
    {
        $this->store->create('t-foreign', 'ctx', 'other-agent', 'hi');
        $record = $this->store->claimNext('w1');
        self::assertNotNull($record);

        $executor = new CountingExecutor(static fn (ExecutionRequest $r): ExecutionResult => $this->completed($r));
        $service  = new TaskExecutionService($executor, $this->store, null, 'chat-agent');

        try {
            $service->executeRecord($record);
            self::fail('expected AgentMismatchException');
        } catch (AgentMismatchException) {
        }

        self::assertSame(0, $executor->calls);
        self::assertSame(A2aTaskState::Working, $this->store->get('t-foreign')->state);
        self::assertSame([], $this->store->get('t-foreign')->history);
    }

    #[Test]
    public function rejectedResultAfterWorkingFailsWithDiagnostic(): void
    {
        $record = $this->claimed();
        $service = new TaskExecutionService(
            new CountingExecutor(static fn (ExecutionRequest $r): ExecutionResult => new ExecutionResult(
                $r->taskId ?? 't-1',
                'ctx',
                A2aTaskState::Rejected,
                error: A2aError::invalidRequest('nope'),
            )),
            $this->store,
            null,
            'chat-agent',
        );

        $done = $service->executeRecord($record);

        self::assertSame(A2aTaskState::Failed, $done->state);
        self::assertSame(['executor_result_invalid'], $this->historyTypes('t-1'));
    }

    #[Test]
    public function unspecifiedAndSubmittedResultsFailWithDiagnostic(): void
    {
        foreach ([A2aTaskState::Unspecified, A2aTaskState::Submitted] as $index => $state) {
            $this->setUp();
            $record  = $this->claimed();
            $service = new TaskExecutionService(
                new CountingExecutor(static fn (ExecutionRequest $r): ExecutionResult => new ExecutionResult(
                    $r->taskId ?? 't-1',
                    'ctx',
                    $state,
                )),
                $this->store,
                null,
                'chat-agent',
            );

            $done = $service->executeRecord($record);

            self::assertSame(A2aTaskState::Failed, $done->state, 'case ' . $index);
            self::assertSame(['executor_result_invalid'], $this->historyTypes('t-1'), 'case ' . $index);
        }
    }

    #[Test]
    public function resultArrivingAfterTerminalRaceIsDiagnosedAndIgnored(): void
    {
        $record = $this->claimed();

        $executor = new CountingExecutor(function (ExecutionRequest $r): ExecutionResult {
            // A concurrent writer finishes the task while we execute.
            $this->store->transition('t-1', A2aTaskState::Completed, 'raced');

            return new ExecutionResult($r->taskId ?? 't-1', 'ctx', A2aTaskState::Failed, error: A2aError::internalError('late failure'));
        });
        $service = new TaskExecutionService($executor, $this->store, null, 'chat-agent');

        $done = $service->executeRecord($record);

        self::assertSame(A2aTaskState::Completed, $done->state);
        self::assertSame('raced', $done->text);
        self::assertSame(['state_transition_rejected'], $this->historyTypes('t-1'));
    }

    #[Test]
    public function workingResultOnWorkingRecordKeepsStateWithoutDiagnostic(): void
    {
        $record  = $this->claimed();
        $service = new TaskExecutionService(
            new CountingExecutor(static fn (ExecutionRequest $r): ExecutionResult => new ExecutionResult(
                $r->taskId ?? 't-1',
                'ctx',
                A2aTaskState::Working,
                messages: [A2aMessage::text('still going', 'ctx')],
                metadata: ['delegation_id' => 'del-1'],
            )),
            $this->store,
            null,
            'chat-agent',
        );

        $done = $service->executeRecord($record);

        self::assertSame(A2aTaskState::Working, $done->state);
        self::assertSame('del-1', $done->metadata['delegation_id'] ?? null);
        self::assertSame([], $this->historyTypes('t-1'));
    }

    #[Test]
    public function runBringsFreshRecordToWorkingBeforeTheExecutor(): void
    {
        $stateAtExecute = null;
        $executor = new CountingExecutor(function (ExecutionRequest $r) use (&$stateAtExecute): ExecutionResult {
            $stateAtExecute = $this->store->get($r->taskId ?? '')->state;

            return $this->completed($r);
        });
        $service = new TaskExecutionService($executor, $this->store, null, 'chat-agent');

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(A2aTaskState::Working, $stateAtExecute);
        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('answer', $result->text());
        // The hop itself writes no synthetic history entries.
        self::assertSame([], $this->historyTypes('t-1'));
    }

    #[Test]
    public function runExecutorThrowPersistsFailedAndReturnsFailedResult(): void
    {
        $executor = new CountingExecutor(static function (): ExecutionResult {
            throw new RuntimeException('boom');
        });
        $service = new TaskExecutionService($executor, $this->store, null, 'chat-agent');

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(A2aTaskState::Failed, $result->state);
        self::assertSame('boom', $result->error?->getMessage());
        self::assertSame(A2aTaskState::Failed, $this->store->get('t-1')->state);
        self::assertSame('boom', $this->store->get('t-1')->error);
    }

    #[Test]
    public function runCancelFlagWinsOverExecutorThrowAtTheFinishCheckpoint(): void
    {
        $executor = new CountingExecutor(function (ExecutionRequest $r): ExecutionResult {
            $this->store->requestCancel($r->taskId ?? '');

            throw new RuntimeException('boom');
        });
        $service = new TaskExecutionService($executor, $this->store, null, 'chat-agent');

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(A2aTaskState::Canceled, $result->state);
        self::assertSame(A2aTaskState::Canceled, $this->store->get('t-1')->state);
    }

    #[Test]
    public function runIdempotentHitNeverReexecutes(): void
    {
        $executor = new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r));
        $service  = new TaskExecutionService($executor, $this->store, null, 'chat-agent');
        $request  = new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1');

        $first  = $service->run($request);
        $second = $service->run($request);

        self::assertSame(1, $executor->calls);
        self::assertSame(A2aTaskState::Completed, $second->state);
        self::assertSame($first->text(), $second->text());
        self::assertArrayNotHasKey('attempts', $second->metadata);
    }

    #[Test]
    public function runDuplicateRaceReturnsTheExistingRecordWithoutExecuting(): void
    {
        // The winner's record already exists in the inner store.
        $this->store->create('t-1', 'ctx', 'chat-agent', 'hi', 'm-1');
        $this->store->transition('t-1', A2aTaskState::Working);
        $this->store->transition('t-1', A2aTaskState::Completed, 'winner answer');

        $executor = new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r));
        $service  = new TaskExecutionService($executor, $this->raceLosingStore(), null, 'chat-agent');

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(0, $executor->calls);
        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame('winner answer', $result->text());
    }

    #[Test]
    public function requestCancelOnWorkingRecordDoesNotNotifyButOnSubmittedDoes(): void
    {
        $listener = new LifecycleRecordingListener();
        $service  = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            $this->store,
            $listener,
            'chat-agent',
        );

        // Submitted: immediate cancel is an actual transition → notify.
        $service->submit(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));
        $listener->transitions = [];
        $canceled = $service->requestCancel('t-1');
        self::assertSame(A2aTaskState::Canceled, $canceled->state);
        self::assertCount(1, $listener->transitions);

        // Working: flag only → no state change, no notification.
        $this->setUp();
        $listener2 = new LifecycleRecordingListener();
        $service2  = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            $this->store,
            $listener2,
            'chat-agent',
        );
        $this->claimed();
        $listener2->transitions = [];
        $flagged = $service2->requestCancel('t-1');
        self::assertSame(A2aTaskState::Working, $flagged->state);
        self::assertTrue($this->store->isCancelRequested('t-1'));
        self::assertCount(0, $listener2->transitions);
    }

    #[Test]
    public function throwingListenerNeverAltersTheOutcomeAndIsReportedOnce(): void
    {
        $listener = new ThrowingListener();
        $handler  = new RecordingFailureHandler();
        $service  = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            $this->store,
            $listener,
            'chat-agent',
            $handler,
        );

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame(A2aTaskState::Completed, $this->store->get('t-1')->state);
        self::assertNotSame([], $handler->failures);
        self::assertSame('transition', $handler->failures[0][1]);
        // §9 floor: the failure is also recorded durably on the record.
        self::assertContains('listener_failure', $this->historyTypes('t-1'));
    }

    #[Test]
    public function throwingListenerIsRecordedDurablyWithoutAFailureHandler(): void
    {
        $service = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            $this->store,
            new ThrowingListener(),
            'chat-agent',
        );

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame(A2aTaskState::Completed, $this->store->get('t-1')->state);
        self::assertContains('listener_failure', $this->historyTypes('t-1'));
    }

    #[Test]
    public function diagnosticPersistenceFailureCannotMaskTheOutcome(): void
    {
        $service = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            new ThrowingDiagnosticStore($this->store),
            new ThrowingListener(),
            'chat-agent',
        );

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame(A2aTaskState::Completed, $this->store->get('t-1')->state);
    }

    #[Test]
    public function throwingEventListenerIsDiagnosedAndDownstreamStillReceivesTheEvent(): void
    {
        $record = $this->claimed();
        $handler = new RecordingFailureHandler();
        $service = new TaskExecutionService(
            new EventEmittingExecutor(),
            $this->store,
            new ThrowingListener(),
            'chat-agent',
            $handler,
        );
        $downstream = new RecordingDownstreamSink();

        $done = $service->executeRecord($record, $downstream);

        self::assertSame(A2aTaskState::Completed, $done->state);
        self::assertCount(2, $downstream->events);
        self::assertContains('listener_failure', $this->historyTypes('t-1'));
        $hooks = array_map(static fn (array $failure): string => $failure[1], $handler->failures);
        self::assertContains('event', $hooks);
    }

    #[Test]
    public function throwingFailureHandlerCannotMaskTheOutcome(): void
    {
        $handler = new class implements ListenerFailureHandlerInterface {
            #[Override]
            public function onListenerFailure(TaskRecord $record, string $hook, Throwable $failure): void
            {
                throw new RuntimeException('handler exploded');
            }
        };
        $service = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            $this->store,
            new ThrowingListener(),
            'chat-agent',
            $handler,
        );

        $result = $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame(A2aTaskState::Completed, $result->state);
        self::assertSame(A2aTaskState::Completed, $this->store->get('t-1')->state);
    }

    #[Test]
    public function submitDuplicateRaceReturnsExistingRecordWithoutExecuting(): void
    {
        // Winner already persisted; the losing store's first probe misses
        // and its create() loses the race, later probes see the winner.
        $this->store->create('t-1', 'ctx', 'chat-agent', 'hi', 'm-1');

        $executor = new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r));
        $service  = new TaskExecutionService($executor, $this->raceLosingStore(), null, 'chat-agent');

        $record = $service->submit(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));

        self::assertSame('t-1', $record->taskId);
        self::assertSame(0, $executor->calls);
    }

    #[Test]
    public function submitExistingMessageReturnsExistingRecord(): void
    {
        $this->store->create('t-1', 'ctx', 'chat-agent', 'hi', 'm-1');
        $service = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            $this->store,
            null,
            'chat-agent',
        );

        $record = $service->submit(new ExecutionRequest(A2aMessage::text('hi again', 'ctx', 'm-1'), taskId: 't-other'));

        self::assertSame('t-1', $record->taskId);
    }

    #[Test]
    public function duplicateRaceMissRethrowsTheOriginalErrorOnSubmitAndRun(): void
    {
        $executor = new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r));
        $service  = new TaskExecutionService($executor, new MissRacingStore($this->store), null, 'chat-agent');
        $request  = new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1');

        try {
            $service->submit($request);
            self::fail('expected A2aError from submit');
        } catch (A2aError) {
        }

        try {
            $service->run($request);
            self::fail('expected A2aError from run');
        } catch (A2aError) {
        }

        self::assertSame(0, $executor->calls);
    }

    #[Test]
    public function unrelatedCreateFailurePropagatesFromSubmit(): void
    {
        $service = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            new ExplodingCreateStore($this->store),
            null,
            'chat-agent',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('create exploded');
        $service->submit(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));
    }

    #[Test]
    public function saveFailureDuringFinishPropagates(): void
    {
        $service = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            new ExplodingSaveStore($this->store),
            null,
            'chat-agent',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('save exploded');
        $service->run(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));
    }

    #[Test]
    public function executorThrowPlusSaveFailurePropagatesThePersistenceFailure(): void
    {
        $record = $this->claimed();
        $executor = new CountingExecutor(static function (): ExecutionResult {
            throw new RuntimeException('boom');
        });
        $service = new TaskExecutionService($executor, new ExplodingTransitionStore($this->store), null, 'chat-agent');

        try {
            $service->executeRecord($record);
            self::fail('expected persistence failure to propagate');
        } catch (RuntimeException $e) {
            // The persistence failure wins; the executor's 'boom' must not mask it.
            self::assertSame('transition exploded', $e->getMessage());
            self::assertSame(1, $executor->calls);
        }
    }

    #[Test]
    public function prepareMetadataFailurePropagatesBeforeAnyPersistence(): void
    {
        $service = new TaskExecutionService(
            new CountingExecutor(fn (ExecutionRequest $r): ExecutionResult => $this->completed($r)),
            $this->store,
            new ThrowingPrepareListener(),
            'chat-agent',
        );

        try {
            $service->submit(new ExecutionRequest(A2aMessage::text('hi', 'ctx', 'm-1'), taskId: 't-1'));
            self::fail('expected RuntimeException');
        } catch (RuntimeException) {
        }

        self::assertFalse($this->store->has('t-1'));
    }

    private function claimed(): TaskRecord
    {
        $this->store->create('t-1', 'ctx', 'chat-agent', 'hi');
        $record = $this->store->claimNext('w1');
        self::assertNotNull($record);

        return $record;
    }

    private function completed(ExecutionRequest $request): ExecutionResult
    {
        return new ExecutionResult(
            $request->taskId ?? 't-1',
            $request->message->contextId,
            A2aTaskState::Completed,
            messages: [A2aMessage::text('answer', $request->message->contextId)],
        );
    }

    /**
     * @return list<string>
     */
    private function historyTypes(string $taskId): array
    {
        return array_map(
            static fn (array $entry): string => $entry['type'],
            $this->store->history($taskId),
        );
    }

    /**
     * A store whose first message-id probe misses and whose create always
     * loses the race, while later probes see the winner's record.
     */
    private function raceLosingStore(): TaskStoreInterface
    {
        $inner = $this->store;

        return new class ($inner) implements TaskStoreInterface {
            private bool $raced = false;

            public function __construct(private readonly InMemoryTaskStore $inner)
            {
            }

            #[Override]
            public function findByMessageId(string $messageId): ?TaskRecord
            {
                if (! $this->raced) {
                    $this->raced = true;

                    return null;
                }

                return $this->inner->findByMessageId($messageId);
            }

            #[Override]
            public function create(
                string $taskId,
                string $contextId,
                string $agentId,
                string $input,
                ?string $messageId = null,
                array $metadata = [],
            ): void {
                throw A2aError::invalidRequest('Task "' . $taskId . '" already exists.');
            }

            #[Override]
            public function get(string $taskId): TaskRecord
            {
                return $this->inner->get($taskId);
            }

            #[Override]
            public function has(string $taskId): bool
            {
                return $this->inner->has($taskId);
            }

            #[Override]
            public function all(int $limit = 50, string $after = ''): array
            {
                return $this->inner->all($limit, $after);
            }

            #[Override]
            public function saveResult(ExecutionResult $result, string $agentId): TaskRecord
            {
                return $this->inner->saveResult($result, $agentId);
            }

            #[Override]
            public function transition(string $taskId, A2aTaskState $next, string $text = '', ?string $error = null): TaskRecord
            {
                return $this->inner->transition($taskId, $next, $text, $error);
            }

            #[Override]
            public function appendEvent(string $taskId, \A2aForge\Core\ExecutionEvent $event): void
            {
                $this->inner->appendEvent($taskId, $event);
            }

            #[Override]
            public function appendDiagnostic(string $taskId, string $type, array $data): void
            {
                $this->inner->appendDiagnostic($taskId, $type, $data);
            }

            #[Override]
            public function requestCancel(string $taskId): TaskRecord
            {
                return $this->inner->requestCancel($taskId);
            }

            #[Override]
            public function isCancelRequested(string $taskId): bool
            {
                return $this->inner->isCancelRequested($taskId);
            }

            #[Override]
            public function claimNext(string $workerId, int $leaseSeconds = 60): ?TaskRecord
            {
                return $this->inner->claimNext($workerId, $leaseSeconds);
            }

            #[Override]
            public function heartbeat(string $taskId, string $workerId, int $leaseSeconds = 60): bool
            {
                return $this->inner->heartbeat($taskId, $workerId, $leaseSeconds);
            }

            #[Override]
            public function purgeExpiredTerminalTasks(int $retentionDays = 30): int
            {
                return $this->inner->purgeExpiredTerminalTasks($retentionDays);
            }
        };
    }
}

final class CountingExecutor implements AgentExecutorInterface
{
    public int $calls = 0;

    /**
     * @param callable(ExecutionRequest): ExecutionResult $handler
     */
    public function __construct(private readonly mixed $handler)
    {
    }

    #[Override]
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        $this->calls++;

        return ($this->handler)($request);
    }
}

final class LifecycleRecordingListener implements TaskLifecycleListener
{
    /** @var list<TaskRecord> */
    public array $transitions = [];

    #[Override]
    public function prepareMetadata(ExecutionRequest $request, string $taskId): array
    {
        return [];
    }

    #[Override]
    public function onTransition(TaskRecord $record): void
    {
        $this->transitions[] = $record;
    }

    #[Override]
    public function onEvent(TaskRecord $record, \A2aForge\Core\ExecutionEvent $event): void
    {
    }
}

final class ThrowingListener implements TaskLifecycleListener
{
    #[Override]
    public function prepareMetadata(ExecutionRequest $request, string $taskId): array
    {
        return [];
    }

    #[Override]
    public function onTransition(TaskRecord $record): void
    {
        throw new RuntimeException('listener exploded');
    }

    #[Override]
    public function onEvent(TaskRecord $record, \A2aForge\Core\ExecutionEvent $event): void
    {
        throw new RuntimeException('listener exploded');
    }
}

final class ThrowingPrepareListener implements TaskLifecycleListener
{
    #[Override]
    public function prepareMetadata(ExecutionRequest $request, string $taskId): array
    {
        throw new RuntimeException('prepare exploded');
    }

    #[Override]
    public function onTransition(TaskRecord $record): void
    {
    }

    #[Override]
    public function onEvent(TaskRecord $record, \A2aForge\Core\ExecutionEvent $event): void
    {
    }
}

final class RecordingFailureHandler implements ListenerFailureHandlerInterface
{
    /** @var list<array{0: TaskRecord, 1: string, 2: Throwable}> */
    public array $failures = [];

    #[Override]
    public function onListenerFailure(TaskRecord $record, string $hook, Throwable $failure): void
    {
        $this->failures[] = [$record, $hook, $failure];
    }
}

/** Executor that emits two events through the sink it is handed. */
final class EventEmittingExecutor implements AgentExecutorInterface
{
    #[Override]
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        $events?->onEvent(new \A2aForge\Core\ExecutionEvent(
            (string) $request->taskId,
            $request->message->contextId,
            \A2aForge\Core\ExecutionEventType::Message,
            message: A2aMessage::text('step one', $request->message->contextId),
        ));
        $events?->onEvent(new \A2aForge\Core\ExecutionEvent(
            (string) $request->taskId,
            $request->message->contextId,
            \A2aForge\Core\ExecutionEventType::Working,
        ));

        return new ExecutionResult(
            (string) $request->taskId,
            $request->message->contextId,
            A2aTaskState::Completed,
            messages: [A2aMessage::text('answer', $request->message->contextId)],
        );
    }
}

final class RecordingDownstreamSink implements ExecutionEventSink
{
    /** @var list<\A2aForge\Core\ExecutionEvent> */
    public array $events = [];

    #[Override]
    public function onEvent(\A2aForge\Core\ExecutionEvent $event): void
    {
        $this->events[] = $event;
    }

    #[Override]
    public function isCancelRequested(): bool
    {
        return false;
    }
}

/** Delegating store base for single-method failure doubles. */
abstract class DelegatingTaskStore implements TaskStoreInterface
{
    public function __construct(protected readonly InMemoryTaskStore $inner)
    {
    }

    #[Override]
    public function create(
        string $taskId,
        string $contextId,
        string $agentId,
        string $input,
        ?string $messageId = null,
        array $metadata = [],
    ): void {
        $this->inner->create($taskId, $contextId, $agentId, $input, $messageId, $metadata);
    }

    #[Override]
    public function get(string $taskId): TaskRecord
    {
        return $this->inner->get($taskId);
    }

    #[Override]
    public function has(string $taskId): bool
    {
        return $this->inner->has($taskId);
    }

    #[Override]
    public function all(int $limit = 50, string $after = ''): array
    {
        return $this->inner->all($limit, $after);
    }

    #[Override]
    public function saveResult(ExecutionResult $result, string $agentId): TaskRecord
    {
        return $this->inner->saveResult($result, $agentId);
    }

    #[Override]
    public function findByMessageId(string $messageId): ?TaskRecord
    {
        return $this->inner->findByMessageId($messageId);
    }

    #[Override]
    public function transition(string $taskId, A2aTaskState $next, string $text = '', ?string $error = null): TaskRecord
    {
        return $this->inner->transition($taskId, $next, $text, $error);
    }

    #[Override]
    public function appendEvent(string $taskId, \A2aForge\Core\ExecutionEvent $event): void
    {
        $this->inner->appendEvent($taskId, $event);
    }

    #[Override]
    public function appendDiagnostic(string $taskId, string $type, array $data): void
    {
        $this->inner->appendDiagnostic($taskId, $type, $data);
    }

    #[Override]
    public function requestCancel(string $taskId): TaskRecord
    {
        return $this->inner->requestCancel($taskId);
    }

    #[Override]
    public function isCancelRequested(string $taskId): bool
    {
        return $this->inner->isCancelRequested($taskId);
    }

    #[Override]
    public function claimNext(string $workerId, int $leaseSeconds = 60): ?TaskRecord
    {
        return $this->inner->claimNext($workerId, $leaseSeconds);
    }

    #[Override]
    public function heartbeat(string $taskId, string $workerId, int $leaseSeconds = 60): bool
    {
        return $this->inner->heartbeat($taskId, $workerId, $leaseSeconds);
    }

    #[Override]
    public function purgeExpiredTerminalTasks(int $retentionDays = 30): int
    {
        return $this->inner->purgeExpiredTerminalTasks($retentionDays);
    }
}

/** Store whose diagnostic port always fails — §9 best-effort semantics. */
final class ThrowingDiagnosticStore extends DelegatingTaskStore
{
    #[Override]
    public function appendDiagnostic(string $taskId, string $type, array $data): void
    {
        throw new RuntimeException('diagnostic store exploded');
    }
}

/** Probe always misses and create always loses with the duplicate shape. */
final class MissRacingStore extends DelegatingTaskStore
{
    #[Override]
    public function findByMessageId(string $messageId): ?TaskRecord
    {
        return null;
    }

    #[Override]
    public function create(
        string $taskId,
        string $contextId,
        string $agentId,
        string $input,
        ?string $messageId = null,
        array $metadata = [],
    ): void {
        throw A2aError::invalidRequest('Task "' . $taskId . '" already exists.');
    }
}

/** create() fails with an unrelated (non-A2aError) persistence failure. */
final class ExplodingCreateStore extends DelegatingTaskStore
{
    #[Override]
    public function create(
        string $taskId,
        string $contextId,
        string $agentId,
        string $input,
        ?string $messageId = null,
        array $metadata = [],
    ): void {
        throw new RuntimeException('create exploded');
    }
}

/** saveResult() always fails — finish persistence must propagate. */
final class ExplodingSaveStore extends DelegatingTaskStore
{
    #[Override]
    public function saveResult(ExecutionResult $result, string $agentId): TaskRecord
    {
        throw new RuntimeException('save exploded');
    }
}

/** transition() always fails — failAfterThrow persistence must propagate. */
final class ExplodingTransitionStore extends DelegatingTaskStore
{
    #[Override]
    public function transition(string $taskId, A2aTaskState $next, string $text = '', ?string $error = null): TaskRecord
    {
        throw new RuntimeException('transition exploded');
    }
}
