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
use A2aForge\Core\TextPart;

final readonly class StreamFrameTranslator
{
    public function toFrame(ExecutionEvent $event, A2aObjectFactory $objects): ?array
    {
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
                ? $this->messageFrame($event)
                : null,
            ExecutionEventType::Diagnostic => null,
            ExecutionEventType::ArtifactUpdate => $event->artifact !== null
                ? $this->artifactFrame($event)
                : null,
        };
    }

    private function messageFrame(ExecutionEvent $event): ?array
    {
        $message = $event->message;

        if ($message === null || $message->parts === []) {
            return null;
        }

        $text = $this->allTextParts($message);

        if ($text === null) {
            return StreamResponseJsonCodec::encode(new StreamResponse(message: $message));
        }

        if ($text === '') {
            return null;
        }

        $artifact = new Artifact(
            artifactId: $event->taskId,
            parts: [new TextPart($text)],
            name: 'assistant',
        );

        $typedEvent = new TaskArtifactUpdateEvent(
            taskId: $event->taskId,
            contextId: $event->contextId,
            artifact: $artifact,
            lastChunk: true,
        );

        return StreamResponseJsonCodec::encode(new StreamResponse(artifactUpdate: $typedEvent));
    }

    private static function allTextParts(Message $message): ?string
    {
        $text = '';

        foreach ($message->parts as $part) {
            if (! $part instanceof TextPart) {
                return null;
            }

            $text .= $part->text;
        }

        return $text;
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
