<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Stream;

use A2aForge\Core\A2aError;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\TaskEventCursorReaderInterface;
use A2aForge\Core\TaskExecutionService;
use A2aForge\Core\TaskStoreInterface;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\StreamFrameTranslator;
use A2aForge\Mezzio\StreamingTaskDriverInterface;
use Closure;
use Psr\Http\Message\StreamInterface;

/**
 * Join-point logic shared by the REST and JSON-RPC streaming
 * handlers. Execution ownership stays with
 * {@see TaskExecutionService} (worker process by default, optional
 * {@see StreamingTaskDriverInterface} for in-process hosts); this
 * service only submits and then tails the persisted history.
 *
 * Join modes (database cursor is internal, never serialized):
 *
 * - Fresh send: initial Submitted Task frame, tail from cursor 0 —
 *   the whole task history is this request's, replay + live tail
 *   are the same code path.
 * - Idempotent send (message id already known): snapshot-join.
 * - Continued send (known task id + new message): snapshot taken
 *   before the driver runs the new turn; tail from that cursor.
 *   Requires a driver (see the driver interface).
 * - Subscribe: snapshot-join; terminal tasks are rejected with
 *   UnsupportedOperation before any stream is created (spec:
 *   SubscribeToTask returns UnsupportedOperationError for
 *   terminal tasks).
 *
 * Streaming without a cursor-reading store is unavailable: the
 * check runs *before* submit so no orphan task is created.
 */
final readonly class TaskStreamingService
{
    public function __construct(
        private TaskStoreInterface $tasks,
        private ?TaskEventCursorReaderInterface $cursorReader,
        private TaskExecutionService $service,
        private A2aObjectFactory $objects = new A2aObjectFactory(),
        private ?StreamingTaskDriverInterface $driver = null,
        private int $pollIntervalMs = 100,
        private int $pageSize = 100,
        private int $maxLifetimeSeconds = 0,
        private ?StreamFrameTranslator $frameTranslator = null,
    ) {
    }

    private function streamFactory(TaskEventCursorReaderInterface $reader): TaskEventStreamFactory
    {
        return new TaskEventStreamFactory($reader, $this->frameTranslator ?? new StreamFrameTranslator(), $this->objects);
    }

    /**
     * @param Closure(array<string, mixed>): string $encodeFrame
     */
    public function startForSend(ExecutionRequest $request, ?string $messageId, Closure $encodeFrame): StreamInterface
    {
        $reader = $this->requireReader();

        $existingByMessage = $this->tasks->findByMessageId($messageId ?? $request->message->messageId);

        try {
            $record = $this->service->submit($request, $messageId);
        } catch (A2aError $error) {
            if ($existingByMessage === null && $request->taskId !== null && $this->tasks->has($request->taskId)) {
                return $this->startContinued($request, $reader, $encodeFrame);
            }

            throw $error;
        }

        if ($existingByMessage !== null) {
            // Idempotent retry of an already-submitted message: join
            // at the current snapshot; execution (if any remains) is
            // already owned by whoever submitted it first.
            $snapshot = $reader->snapshotWithCursor($record->taskId);

            return $this->streamFactory($reader)->create(
                $record->taskId,
                ['task' => $this->objects->taskFromRecord($snapshot->task)],
                $snapshot->databaseCursor,
                $encodeFrame,
                $this->pollIntervalMs,
                $this->pageSize,
                $this->maxLifetimeSeconds,
            );
        }

        if ($this->driver !== null) {
            $this->driver->drive($this->service, $record, $request);
        }

        return $this->streamFactory($reader)->create(
            $record->taskId,
            ['task' => $this->objects->initialTask($record->taskId, $record->contextId)],
            0,
            $encodeFrame,
            $this->pollIntervalMs,
            $this->pageSize,
            $this->maxLifetimeSeconds,
        );
    }

    /**
     * @param Closure(array<string, mixed>): string $encodeFrame
     */
    public function startForSubscribe(string $taskId, Closure $encodeFrame): StreamInterface
    {
        $reader   = $this->requireReader();
        $snapshot = $reader->snapshotWithCursor($taskId);

        if ($snapshot->task->isTerminal()) {
            throw A2aError::unsupportedOperation(
                'Cannot subscribe to a task that is already in a terminal state.',
            );
        }

        return $this->streamFactory($reader)->create(
            $taskId,
            ['task' => $this->objects->taskFromRecord($snapshot->task)],
            $snapshot->databaseCursor,
            $encodeFrame,
            $this->pollIntervalMs,
            $this->pageSize,
            $this->maxLifetimeSeconds,
        );
    }

    public function isAvailable(): bool
    {
        return $this->cursorReader !== null;
    }

    /**
     * @param Closure(array<string, mixed>): string $encodeFrame
     */
    private function startContinued(ExecutionRequest $request, TaskEventCursorReaderInterface $reader, Closure $encodeFrame): StreamInterface
    {
        $taskId = (string) $request->taskId;
        $record = $this->tasks->get($taskId);

        if ($record->isTerminal()) {
            // Mirror the buffered binding: a new message on a
            // terminal task produces no execution; stream the final
            // snapshot and close.
            $snapshot = $reader->snapshotWithCursor($taskId);

            return $this->streamFactory($reader)->create(
                $taskId,
                ['task' => $this->objects->taskFromRecord($snapshot->task)],
                $snapshot->databaseCursor,
                $encodeFrame,
                $this->pollIntervalMs,
                $this->pageSize,
                $this->maxLifetimeSeconds,
            );
        }

        if ($this->driver === null) {
            throw A2aError::unsupportedOperation(
                'Streaming a new message on an existing task requires a streaming execution driver '
                . 'or a task worker that owns continued turns.',
            );
        }

        $snapshot = $reader->snapshotWithCursor($taskId);
        $this->driver->drive($this->service, $record, $request);

        return $this->streamFactory($reader)->create(
            $taskId,
            ['task' => $this->objects->taskFromRecord($snapshot->task)],
            $snapshot->databaseCursor,
            $encodeFrame,
            $this->pollIntervalMs,
            $this->pageSize,
            $this->maxLifetimeSeconds,
        );
    }

    private function requireReader(): TaskEventCursorReaderInterface
    {
        if ($this->cursorReader === null) {
            throw A2aError::unsupportedOperation(
                'Streaming is not available: the task store does not support event cursor reading.',
            );
        }

        return $this->cursorReader;
    }
}
