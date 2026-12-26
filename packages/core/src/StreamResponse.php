<?php
declare(strict_types=1);

namespace A2aForge\Core;

final class StreamResponse
{
    public function __construct(
        public readonly ?Task $task = null,
        public readonly ?Message $message = null,
        public readonly ?TaskStatusUpdateEvent $statusUpdate = null,
        public readonly ?TaskArtifactUpdateEvent $artifactUpdate = null,
    ) {
        $count = (int)($task !== null) + (int)($message !== null) + (int)($statusUpdate !== null) + (int)($artifactUpdate !== null);
        if ($count !== 1) {
            throw new \InvalidArgumentException('StreamResponse must contain exactly one variant.');
        }
    }
}

