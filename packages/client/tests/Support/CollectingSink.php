<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests\Support;

use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;

use function count;

/**
 * Collecting sink double. When constructed with a cancel
 * threshold, {@see isCancelRequested()} turns true once that many
 * events have been delivered — exercising the streaming clients'
 * unsubscribe path without threads or timers.
 */
final class CollectingSink implements ExecutionEventSink
{
    /** @var list<ExecutionEvent> */
    public array $events = [];

    public function __construct(
        private readonly ?int $cancelAfterEvents = null,
    ) {
    }

    public function onEvent(ExecutionEvent $event): void
    {
        $this->events[] = $event;
    }

    public function isCancelRequested(): bool
    {
        return $this->cancelAfterEvents !== null && count($this->events) >= $this->cancelAfterEvents;
    }
}
