<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Mezzio\A2aObjectFactory;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;

/**
 * Stream-frame rendering: renders one native execution event as exactly
 * one A2A StreamResponse frame (`statusUpdate` or `artifactUpdate`), or
 * null when the event carries no frame.
 *
 * Depends only on CORE types ({@see ExecutionEvent},
 * {@see A2aObjectFactory}). No incremental streaming behavior is
 * introduced; handlers buffer frames exactly as before.
 */
final readonly class StreamFrameTranslator
{
    /**
     * @return array<string, mixed>|null
     */
    public function toFrame(ExecutionEvent $event, A2aObjectFactory $objects): ?array
    {
        return match ($event->type) {
            ExecutionEventType::StateChanged,
            ExecutionEventType::Working,
            ExecutionEventType::Completed,
            ExecutionEventType::Failed,
            ExecutionEventType::Canceled => $event->state !== null
                ? ['statusUpdate' => $objects->statusUpdate($event->taskId, $event->contextId, $event->state)]
                : null,
            ExecutionEventType::Message => $event->message !== null && $event->message->plainText() !== ''
                ? [
                    'artifactUpdate' => [
                        'taskId'    => $event->taskId,
                        'contextId' => $event->contextId,
                        'artifact'  => [
                            'artifactId' => $event->taskId,
                            'name'       => 'assistant',
                            'parts'      => [$objects->textPart($event->message->plainText())],
                        ],
                        'lastChunk' => true,
                    ],
                ]
                : null,
            ExecutionEventType::Diagnostic => null,
            ExecutionEventType::ArtifactUpdate => $event->artifact !== null
                ? [
                    'artifactUpdate' => [
                        'taskId'    => $event->taskId,
                        'contextId' => $event->contextId,
                        'artifact'  => $event->artifact,
                        'lastChunk' => true,
                    ],
                ]
                : null,
        };
    }
}
