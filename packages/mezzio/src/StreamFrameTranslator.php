<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\Artifact;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\Message;
use A2aForge\Core\StreamResponse;
use A2aForge\Core\StreamResponseJsonCodec;
use A2aForge\Core\TaskArtifactUpdateEvent;
use A2aForge\Core\TaskStatus;
use A2aForge\Core\TaskStatusUpdateEvent;
use A2aForge\Core\TaskState;

final class StreamFrameTranslator
{
    private ?TaskState $lastState = null;

    public function toFrame(ExecutionEvent $event): ?array
    {
        if ($event->state !== null) {
            $this->lastState = $event->state;
        }

        return match ($event->type) {
            ExecutionEventType::StateChanged,
            ExecutionEventType::Working,
            ExecutionEventType::Completed,
            ExecutionEventType::Failed,
            ExecutionEventType::Canceled => $event->state !== null
                ? StreamResponseJsonCodec::encode(new StreamResponse(
                    statusUpdate: new TaskStatusUpdateEvent(
                        taskId: $event->taskId,
                        contextId: $event->contextId,
                        status: new TaskStatus($event->state, null, new \DateTimeImmutable()),
                        metadata: $event->metadata !== [] ? $event->metadata : null,
                    ),
                ))
                : null,
            ExecutionEventType::Message => $event->message !== null
                ? StreamResponseJsonCodec::encode(new StreamResponse(
                    statusUpdate: new TaskStatusUpdateEvent(
                        taskId: $event->taskId,
                        contextId: $event->contextId,
                        status: new TaskStatus(
                            $this->lastState ?? TaskState::Working,
                            $event->message,
                            new \DateTimeImmutable(),
                        ),
                    ),
                ))
                : null,
            ExecutionEventType::Diagnostic => null,
            ExecutionEventType::ArtifactUpdate => $event->artifact !== null
                ? $this->artifactFrame($event)
                : null,
        };
    }

    private function artifactFrame(ExecutionEvent $event): ?array
    {
        $artifact = $event->artifact;

        if (! $artifact instanceof Artifact) {
            return null;
        }

        $typedEvent = new TaskArtifactUpdateEvent(
            taskId: $event->taskId,
            contextId: $event->contextId,
            artifact: $artifact,
            append: $event->artifactAppend ? true : null,
            lastChunk: $event->artifactLastChunk ?? ! $event->artifactAppend,
        );

        return StreamResponseJsonCodec::encode(new StreamResponse(artifactUpdate: $typedEvent));
    }
}
