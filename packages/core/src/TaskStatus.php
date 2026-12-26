<?php
declare(strict_types=1);

namespace A2aForge\Core;

final class TaskStatus
{
    public function __construct(
        public readonly TaskState $state,
        public readonly ?Message $message = null,
        public readonly ?\DateTimeImmutable $timestamp = null,
    ) {
    }
}

