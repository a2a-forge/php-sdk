<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Stream;

use A2aForge\Core\A2aError;
use A2aForge\Core\TaskEventCursorReaderInterface;
use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Mezzio\StreamFrameTranslator;
use Closure;
use Generator;
use Psr\Http\Message\StreamInterface;

use function class_exists;
use function connection_aborted;
use function json_encode;
use function microtime;
use function sprintf;
use function usleep;

/**
 * Builds the lazy SSE body for one task stream from the persisted
 * event history (Option A cursor-tail).
 *
 * The caller fixes the join point: an initial frame plus the
 * database cursor to start tailing from. `eventsAfter()` advances
 * by the page's database cursor — never by execution sequence —
 * and diagnostic/unknown rows are skipped by the translator while
 * still advancing the cursor. The stream closes only after a
 * terminal snapshot has been observed *and* every persisted event
 * up to that snapshot's cursor has been emitted (drained); a
 * terminal snapshot alone never truncates unread events.
 *
 * Only an empty page (no new rows examined) costs a snapshot read
 * for the terminal check; non-empty pages are followed immediately
 * without sleeping, so backlogs drain at page speed.
 *
 * `$maxLifetimeSeconds` (0 = unlimited) is a hard upper bound on the
 * stream's lifetime, checked on every iteration — busy and idle
 * alike. When it fires the stream ends immediately: terminal drain
 * is not completed and any unfetched backlog is dropped; frames
 * already yielded stand. Task disappearance mid-stream (either read
 * reporting TASK_NOT_FOUND) ends the stream quietly.
 *
 * Disconnect: each poll iteration checks `connection_aborted()`
 * (effective on classic SAPIs). Under Swoole no client-connected
 * signal reaches a PSR-7 stream, so a gone subscriber's generator
 * may poll until terminal/max-lifetime — it holds a coroutine, not
 * the worker, and never touches task execution. Persistence
 * failures other than task-not-found propagate out of the read.
 */
final readonly class TaskEventStreamFactory
{
    /**
     * @param null|Closure(): float $now time source returning seconds
     *                                   (microtime-compatible); injectable for deterministic tests
     */
    public function __construct(
        private TaskEventCursorReaderInterface $cursorReader,
        private StreamFrameTranslator $translator = new StreamFrameTranslator(),
        private A2aObjectFactory $objects = new A2aObjectFactory(),
        private ?Closure $now = null,
    ) {
    }

    /**
     * @param array<string, mixed> $initialFrame first StreamResponse frame (task snapshot shape)
     * @param Closure(array<string, mixed>): string $encodeFrame binding-specific SSE chunk encoder
     */
    public function create(
        string $taskId,
        array $initialFrame,
        int $startCursor,
        Closure $encodeFrame,
        int $pollIntervalMs = 100,
        int $pageSize = 100,
        int $maxLifetimeSeconds = 0,
    ): StreamInterface {
        return new LazySseStream($this->frames(
            $taskId,
            $initialFrame,
            $startCursor,
            $encodeFrame,
            $pollIntervalMs,
            $pageSize,
            $maxLifetimeSeconds,
        ));
    }

    /**
     * @param array<string, mixed> $initialFrame
     * @param Closure(array<string, mixed>): string $encodeFrame
     * @return Generator<int, string>
     */
    private function frames(
        string $taskId,
        array $initialFrame,
        int $cursor,
        Closure $encodeFrame,
        int $pollIntervalMs,
        int $pageSize,
        int $maxLifetimeSeconds,
    ): Generator {
        $now       = $this->now ?? static fn(): float => microtime(true);
        $startedAt = $now();

        yield $encodeFrame($initialFrame);

        while (true) {
            if (connection_aborted() > 0) {
                return;
            }

            if ($maxLifetimeSeconds > 0 && $now() - $startedAt > $maxLifetimeSeconds) {
                return;
            }

            try {
                $page = $this->cursorReader->eventsAfter($taskId, $cursor, $pageSize);
            } catch (A2aError $error) {
                if ($error->reason === 'TASK_NOT_FOUND') {
                    // Task vanished mid-stream: nothing further can be
                    // delivered; end the stream quietly.
                    return;
                }

                throw $error;
            }

            $examinedNewRows = $page->databaseCursor !== $cursor;
            $cursor          = $page->databaseCursor;

            foreach ($page->events as $event) {
                $frame = $this->translator->toFrame($event, $this->objects);
                if ($frame !== null) {
                    yield $encodeFrame($frame);
                }
            }

            if ($examinedNewRows) {
                continue;
            }

            try {
                $snapshot = $this->cursorReader->snapshotWithCursor($taskId);
            } catch (A2aError $error) {
                if ($error->reason === 'TASK_NOT_FOUND') {
                    // Task vanished between the page read and the
                    // snapshot: nothing further can be delivered.
                    return;
                }

                throw $error;
            }

            if ($snapshot->task->isTerminal() && $snapshot->databaseCursor <= $cursor) {
                return;
            }

            self::wait($pollIntervalMs / 1000);
        }
    }

    /**
     * Frame encoder for the REST binding: one bare StreamResponse
     * per `data:` payload.
     */
    public static function sseChunk(array $frame): string
    {
        return sprintf("data: %s\n\n", json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Coroutine-aware pause. Inside a Swoole coroutine a plain
     * `usleep()` would stall the whole worker (and every other
     * stream on it), so the wait must yield the coroutine instead.
     * ext-swoole is an optional host capability — feature-detected,
     * never required by this package.
     */
    private static function wait(float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        if (class_exists('Swoole\\Coroutine') && (int) \Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep($seconds);

            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }
}
