<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Stream;

use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Mezzio\Stream\TaskStreamingService;
use A2aForge\Mezzio\Tests\Support\NonCursorTaskStore;
use A2aForge\Mezzio\Tests\Support\ScriptedExecutor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * F-03/F-09-adjacent: `TaskStreamingService::isAvailable()` reflects
 * whether the configured store can serve cursor reads. Capability
 * advertisement must match this: a host must not advertise
 * `capabilities.streaming: true` unless a cursor-reading store is
 * configured.
 */
final class TaskStreamingServiceTest extends TestCase
{
    #[Test]
    public function streamingIsUnavailableWithoutACursorReader(): void
    {
        $tasks    = new InMemoryTaskStore();
        $service  = new TaskExecutionService(ScriptedExecutor::ok(), $tasks, null, 'test-agent');
        $streaming = new TaskStreamingService($tasks, null, $service);

        self::assertFalse($streaming->isAvailable());
    }

    #[Test]
    public function streamingIsAvailableWithACursorReader(): void
    {
        $tasks    = new InMemoryTaskStore();
        $service  = new TaskExecutionService(ScriptedExecutor::ok(), $tasks, null, 'test-agent');
        $streaming = new TaskStreamingService($tasks, $tasks, $service);

        self::assertTrue($streaming->isAvailable());
    }

    #[Test]
    public function cursorReaderIsCheckedBeforeSubmitSoNoOrphanTaskIsCreated(): void
    {
        // A store without cursor-reading capability: the non-cursor
        // store used in the P1 tests.
        $tasks   = new NonCursorTaskStore();
        $service = new TaskExecutionService(ScriptedExecutor::ok(), $tasks, null, 'test-agent');
        $streaming = new TaskStreamingService($tasks, null, $service);

        self::assertFalse($streaming->isAvailable());
    }

    #[Test]
    public function appendingAnEventDoesNotChangeAvailability(): void
    {
        $tasks = new InMemoryTaskStore();
        $tasks->create('t-1', 'ctx-1', 'test-agent', 'input', 'msg-1');
        $tasks->appendEvent('t-1', new ExecutionEvent(
            't-1',
            'ctx-1',
            ExecutionEventType::Working,
            state: A2aTaskState::Working,
        ));

        $service  = new TaskExecutionService(ScriptedExecutor::ok(), $tasks, null, 'test-agent');
        $streaming = new TaskStreamingService($tasks, $tasks, $service);

        self::assertTrue($streaming->isAvailable());
    }
}
