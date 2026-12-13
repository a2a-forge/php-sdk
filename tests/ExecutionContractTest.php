<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\A2aMessage;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskLifecycleListener;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\InMemoryTaskStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_key_last;

/**
 * E1 Step 2 verification: native contracts behave, and the service owns the
 * lifecycle (submit idempotency, run persistence, executeRecord terminal
 * handling, cooperative cancel) without executor-store coupling.
 */
final class ExecutionContractTest extends TestCase
{
    #[Test]
    public function messageTextReadsFirstTextPart(): void
    {
        $message = A2aMessage::fromArray([
            'messageId' => 'm1',
            'contextId' => 'c1',
            'role'      => 'user',
            'parts'     => [['data' => ['x' => 1]], ['text' => 'hello']],
        ]);

        self::assertSame('hello', $message->plainText());
        self::assertSame('', A2aMessage::text('', 'c1')->plainText());
    }

    #[Test]
    public function submitIsIdempotentByMessageId(): void
    {
        $service = $this->service(new OkExecutor());

        $first  = $service->submit($this->request('m-1'));
        $second = $service->submit($this->request('m-1'));

        self::assertSame($first->taskId, $second->taskId);
        self::assertSame(A2aTaskState::Submitted, $first->state);
    }

    #[Test]
    public function runExecutesAndPersistsTerminalResult(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService(new OkExecutor(), $store, null, 'chat-agent');

        $result = $service->run($this->request('m-2'));

        self::assertTrue($result->isTerminal());
        self::assertSame('answer: hi', $result->text());
        self::assertSame(A2aTaskState::Completed, $store->get($result->taskId)->state);
    }

    #[Test]
    public function executeRecordCompletesClaimedTask(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService(new OkExecutor(), $store, null, 'chat-agent');
        $record  = $service->submit($this->request('m-3'));

        // Worker path (mirrors legacy): the record is claimed (-> Working)
        // before executeRecord drives it to a terminal state.
        $claimed = $store->claimNext('worker-1');
        self::assertNotNull($claimed);
        self::assertSame($record->taskId, $claimed->taskId);

        $done = $service->executeRecord($claimed);

        self::assertSame(A2aTaskState::Completed, $done->state);
        self::assertSame('answer: hi', $done->text);
    }

    #[Test]
    public function executeRecordHonoursCancelRequest(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService(new OkExecutor(), $store, null, 'chat-agent');
        $record  = $service->submit($this->request('m-4'));

        $claimed = $store->claimNext('worker-1');
        self::assertNotNull($claimed);

        // Cancel on a claimed (Working) task only flags it; the worker
        // performs the terminal transition, exactly as legacy does.
        $service->requestCancel($claimed->taskId);

        $done = $service->executeRecord($claimed);

        self::assertSame(A2aTaskState::Canceled, $done->state);
    }

    #[Test]
    public function eventsArePersistedWithSequence(): void
    {
        $store   = new InMemoryTaskStore();
        $service = new TaskExecutionService(new EmittingExecutor(), $store, null, 'chat-agent');
        $record  = $service->submit($this->request('m-5'));

        $claimed = $store->claimNext('worker-1');
        self::assertNotNull($claimed);

        $service->executeRecord($claimed);

        $history = $store->get($record->taskId)->history;
        self::assertNotEmpty($history);
        self::assertSame('state_changed', $history[0]['type']);
        self::assertSame(1, $history[0]['data']['sequence']);
    }

    #[Test]
    public function listenerPreparesMetadataAndSeesTransitions(): void
    {
        $listener = new RecordingListener();
        $store    = new InMemoryTaskStore();
        $service  = new TaskExecutionService(new OkExecutor(), $store, $listener, 'chat-agent');

        $service->run($this->request('m-6'));

        self::assertNotEmpty($listener->prepared);
        self::assertNotEmpty($listener->transitions);
        self::assertSame(A2aTaskState::Completed, $listener->transitions[array_key_last($listener->transitions)]->state);
    }

    #[Test]
    public function workingExecutorResultTransitionsSubmittedRecordToWorking(): void
    {
        $service = $this->service(new WorkingForeverExecutor());
        $record  = $service->submit($this->request('m-7'));

        $done = $service->executeRecord($record);

        self::assertSame(A2aTaskState::Working, $done->state);
    }

    private function service(AgentExecutorInterface $executor): TaskExecutionService
    {
        return new TaskExecutionService($executor, new InMemoryTaskStore(), null, 'chat-agent');
    }

    private function request(string $messageId): ExecutionRequest
    {
        return new ExecutionRequest(A2aMessage::text('hi', 'ctx-1', $messageId));
    }
}

/** Helper for runRecordState used above via service internals. */
final class OkExecutor implements AgentExecutorInterface
{
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        return new ExecutionResult(
            $request->taskId ?? 'generated',
            $request->message->contextId,
            A2aTaskState::Completed,
            messages: [A2aMessage::text('answer: hi', $request->message->contextId)],
        );
    }
}

final class EmittingExecutor implements AgentExecutorInterface
{
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        $events?->onEvent(new ExecutionEvent(
            $request->taskId ?? 'generated',
            $request->message->contextId,
            ExecutionEventType::StateChanged,
            state: A2aTaskState::Working,
        ));

        return new ExecutionResult(
            $request->taskId ?? 'generated',
            $request->message->contextId,
            A2aTaskState::Completed,
            messages: [A2aMessage::text('answer: hi', $request->message->contextId)],
        );
    }
}

final class WorkingForeverExecutor implements AgentExecutorInterface
{
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        return new ExecutionResult(
            $request->taskId ?? 'generated',
            $request->message->contextId,
            A2aTaskState::Working,
        );
    }
}

final class RecordingListener implements TaskLifecycleListener
{
    /** @var list<string> */
    public array $prepared = [];

    /** @var list<TaskRecord> */
    public array $transitions = [];

    public function prepareMetadata(ExecutionRequest $request, string $taskId): array
    {
        $this->prepared[] = $taskId;

        return ['listener_seen' => true];
    }

    public function onTransition(TaskRecord $record): void
    {
        $this->transitions[] = $record;
    }

    public function onEvent(TaskRecord $record, ExecutionEvent $event): void
    {
    }
}
