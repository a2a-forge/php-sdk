<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\ForwardingEventSink;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\ListenerFailureHandlerInterface;
use A2aForge\Core\TaskLifecycleListener;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskStoreInterface;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

use function array_map;
use function array_column;

/**
 * G0 (S0): downstream sink failures are isolated exactly like listener
 * failures — the event is persisted first, the failure is diagnosed
 * durably and reported to the failure handler, and nothing propagates
 * into the executor. Persistence failures remain visible.
 */
final class ForwardingEventSinkTest extends TestCase
{
    private InMemoryTaskStore $store;

    private TaskRecord $record;

    protected function setUp(): void
    {
        $this->store  = new InMemoryTaskStore();
        $this->store->create('t-1', 'ctx-1', 'agent-1', 'input');
        $this->record = $this->store->get('t-1');
    }

    #[Test]
    public function throwingDownstreamDoesNotPropagateAndEventIsPersistedFirst(): void
    {
        $downstream = new ThrowingDownstreamSink();
        $sink       = new ForwardingEventSink($this->store, $this->record, $downstream);

        // Must not throw.
        $sink->onEvent($this->workingEvent());

        self::assertSame(1, $downstream->calls);
        $history = $this->store->get('t-1')->history;
        self::assertCount(2, $history, 'event row plus listener_failure diagnostic row');
        self::assertSame('working', $history[0]['type']);
    }

    #[Test]
    public function downstreamFailureIsDiagnosedAndReportedToTheFailureHandler(): void
    {
        $handler = new ForwardingRecordingFailureHandler();
        $sink    = new ForwardingEventSink($this->store, $this->record, new ThrowingDownstreamSink(), null, $handler);

        $sink->onEvent($this->workingEvent());

        $diagnostics = $this->diagnosticRows();
        self::assertCount(1, $diagnostics);
        self::assertSame('downstream', $diagnostics[0]['data']['hook']);
        self::assertSame(RuntimeException::class, $diagnostics[0]['data']['exception']);
        self::assertStringContainsString('downstream exploded', (string) $diagnostics[0]['data']['message']);

        self::assertCount(1, $handler->failures);
        self::assertSame('downstream', $handler->failures[0]['hook']);
        self::assertInstanceOf(RuntimeException::class, $handler->failures[0]['failure']);
        self::assertSame('t-1', $handler->failures[0]['record']->taskId);
    }

    #[Test]
    public function throwingDiagnosticPersistenceCannotPropagateADownstreamFailure(): void
    {
        $store   = new SabotageStore($this->store, failDiagnostic: true);
        $handler = new ForwardingRecordingFailureHandler();
        $sink    = new ForwardingEventSink($store, $this->record, new ThrowingDownstreamSink(), null, $handler);

        $sink->onEvent($this->workingEvent());

        // Event persisted; diagnostic write failed but was swallowed;
        // the failure handler was still invoked exactly once.
        self::assertSame('working', $this->store->get('t-1')->history[0]['type']);
        self::assertCount(1, $handler->failures);
        self::assertSame('downstream', $handler->failures[0]['hook']);
    }

    #[Test]
    public function throwingFailureHandlerCannotPropagateADownstreamFailure(): void
    {
        $handler = new ForwardingThrowingFailureHandler();
        $sink    = new ForwardingEventSink($this->store, $this->record, new ThrowingDownstreamSink(), null, $handler);

        $sink->onEvent($this->workingEvent());

        self::assertSame('working', $this->store->get('t-1')->history[0]['type']);
        self::assertNotSame([], $this->diagnosticRows());
    }

    #[Test]
    public function nonThrowingDownstreamReceivesExactlyOneEventWithAssignedSequence(): void
    {
        $downstream = new ForwardingRecordingDownstreamSink();
        $sink       = new ForwardingEventSink($this->store, $this->record, $downstream);

        $sink->onEvent($this->workingEvent());
        $sink->onEvent($this->completedEvent());

        self::assertCount(2, $downstream->events);
        self::assertSame(1, $downstream->events[0]->sequence);
        self::assertSame(2, $downstream->events[1]->sequence);

        $history = $this->store->get('t-1')->history;
        self::assertSame(1, $history[0]['data']['sequence']);
        self::assertSame(2, $history[1]['data']['sequence']);
        self::assertSame([], $this->diagnosticRows());
    }

    #[Test]
    public function persistenceFailureStillPropagatesAndDownstreamIsNotCalled(): void
    {
        $store      = new SabotageStore($this->store, failAppendEvent: true);
        $downstream = new ForwardingRecordingDownstreamSink();
        $sink       = new ForwardingEventSink($store, $this->record, $downstream);

        try {
            $sink->onEvent($this->workingEvent());
            self::fail('expected the persistence failure to propagate');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('append exploded', $e->getMessage());
        }

        self::assertSame([], $downstream->events);
    }

    #[Test]
    public function throwingListenerAndThrowingDownstreamAreBothIsolated(): void
    {
        $handler = new ForwardingRecordingFailureHandler();
        $listener = new ForwardingThrowingListener();
        $sink = new ForwardingEventSink(
            $this->store,
            $this->record,
            new ThrowingDownstreamSink(),
            $listener,
            $handler,
        );

        $sink->onEvent($this->workingEvent());

        self::assertSame(1, $listener->calls);
        $hooks = array_map(static fn (array $f): string => $f['hook'], $handler->failures);
        self::assertSame(['event', 'downstream'], $hooks);

        $diagnosticHooks = array_map(
            static fn (array $row): string => (string) ($row['data']['hook'] ?? ''),
            $this->diagnosticRows(),
        );
        self::assertSame(['event', 'downstream'], $diagnosticHooks);
        self::assertSame('working', $this->store->get('t-1')->history[0]['type']);
    }

    #[Test]
    public function nullDownstreamKeepsExistingBehaviour(): void
    {
        $sink = new ForwardingEventSink($this->store, $this->record);

        $sink->onEvent($this->workingEvent());

        self::assertCount(1, $this->store->get('t-1')->history);
        self::assertSame([], $this->diagnosticRows());
    }

    private function workingEvent(): ExecutionEvent
    {
        return new ExecutionEvent('t-1', 'ctx-1', ExecutionEventType::Working, state: A2aTaskState::Working);
    }

    private function completedEvent(): ExecutionEvent
    {
        return new ExecutionEvent('t-1', 'ctx-1', ExecutionEventType::Completed, state: A2aTaskState::Completed);
    }

    /**
     * @return list<array{type: string, data: array<string, mixed>, at: string}>
     */
    private function diagnosticRows(): array
    {
        $rows = [];

        foreach ($this->store->get('t-1')->history as $row) {
            if ($row['type'] === 'listener_failure' && is_array($row['data'])) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}

final class ThrowingDownstreamSink implements ExecutionEventSink
{
    public int $calls = 0;

    #[Override]
    public function onEvent(ExecutionEvent $event): void
    {
        ++$this->calls;

        throw new RuntimeException('downstream exploded');
    }

    #[Override]
    public function isCancelRequested(): bool
    {
        return false;
    }
}

final class ForwardingRecordingDownstreamSink implements ExecutionEventSink
{
    /** @var list<ExecutionEvent> */
    public array $events = [];

    #[Override]
    public function onEvent(ExecutionEvent $event): void
    {
        $this->events[] = $event;
    }

    #[Override]
    public function isCancelRequested(): bool
    {
        return false;
    }
}

final class ForwardingThrowingListener implements TaskLifecycleListener
{
    public int $calls = 0;

    /** @return array<string, mixed> */
    #[Override]
    public function prepareMetadata(ExecutionRequest $request, string $taskId): array
    {
        return [];
    }

    #[Override]
    public function onTransition(TaskRecord $record): void
    {
    }

    #[Override]
    public function onEvent(TaskRecord $record, ExecutionEvent $event): void
    {
        ++$this->calls;

        throw new RuntimeException('listener exploded');
    }
}

final class ForwardingRecordingFailureHandler implements ListenerFailureHandlerInterface
{
    /** @var list<array{record: TaskRecord, hook: string, failure: Throwable}> */
    public array $failures = [];

    #[Override]
    public function onListenerFailure(TaskRecord $record, string $hook, Throwable $failure): void
    {
        $this->failures[] = ['record' => $record, 'hook' => $hook, 'failure' => $failure];
    }
}

final class ForwardingThrowingFailureHandler implements ListenerFailureHandlerInterface
{
    #[Override]
    public function onListenerFailure(TaskRecord $record, string $hook, Throwable $failure): void
    {
        throw new RuntimeException('failure handler exploded');
    }
}

/**
 * Delegating store decorator with switchable failure injection.
 */
final class SabotageStore implements TaskStoreInterface
{
    public function __construct(
        private readonly TaskStoreInterface $inner,
        private readonly bool $failDiagnostic = false,
        private readonly bool $failAppendEvent = false,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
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

    /** @return list<TaskRecord> */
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
    public function appendEvent(string $taskId, ExecutionEvent $event): void
    {
        if ($this->failAppendEvent) {
            throw new RuntimeException('append exploded');
        }

        $this->inner->appendEvent($taskId, $event);
    }

    /** @param array<string, mixed> $data */
    #[Override]
    public function appendDiagnostic(string $taskId, string $type, array $data): void
    {
        if ($this->failDiagnostic) {
            throw new RuntimeException('diagnostic exploded');
        }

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
