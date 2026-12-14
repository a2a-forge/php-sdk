<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\A2aMessage;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;

use function array_key_exists;
use function is_array;
use function is_string;

/**
 * Stream-frame rendering: renders one native execution event as exactly
 * one A2A StreamResponse frame, or null when the event carries no frame.
 *
 * Mapping:
 * - State events become `statusUpdate` frames.
 * - `Message` events whose parts are all text become `artifactUpdate`
 *   frames (the `assistant` artifact), matching how the blocking
 *   bindings present agent text (the `result` artifact on Completed).
 *   The texts of all text parts are concatenated; a message whose
 *   concatenated text is empty carries no frame.
 * - `Message` events containing any non-text part (file or structured
 *   data, including mixed-content messages) become spec `message`
 *   frames preserving every part verbatim — text is never extracted
 *   and re-wrapped for such messages, so no content is discarded.
 * - `ArtifactUpdate` events pass their artifact through with chunk
 *   semantics from the event: `append` is emitted only when the event
 *   is an append chunk, and `lastChunk` is the event's explicit flag
 *   when set, derived as `!append` otherwise (a complete artifact is
 *   its own last chunk).
 *
 * Depends only on CORE types ({@see ExecutionEvent},
 * {@see A2aObjectFactory}).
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
            ExecutionEventType::Message => $event->message !== null
                ? $this->messageFrame($event, $objects)
                : null,
            ExecutionEventType::Diagnostic => null,
            ExecutionEventType::ArtifactUpdate => $event->artifact !== null
                ? ['artifactUpdate' => $this->artifactUpdate($event)]
                : null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function messageFrame(ExecutionEvent $event, A2aObjectFactory $objects): ?array
    {
        $message = $event->message;

        if ($message === null || $message->parts === []) {
            return null;
        }

        $text = self::allTextParts($message);

        if ($text === null) {
            return ['message' => $objects->wireMessage($message, $event->taskId)];
        }

        if ($text === '') {
            return null;
        }

        return [
            'artifactUpdate' => [
                'taskId'    => $event->taskId,
                'contextId' => $event->contextId,
                'artifact'  => [
                    'artifactId' => $event->taskId,
                    'name'       => 'assistant',
                    'parts'      => [$objects->textPart($text)],
                ],
                'lastChunk' => true,
            ],
        ];
    }

    /**
     * Concatenated text when every part is a text part, else null
     * (meaning: the message carries file/data content and must be
     * streamed as a whole message, never reduced to its text).
     */
    private static function allTextParts(A2aMessage $message): ?string
    {
        $text = '';

        foreach ($message->parts as $part) {
            if (! is_array($part) || array_key_exists('file', $part) || array_key_exists('data', $part)) {
                return null;
            }

            $partText = $part['text'] ?? null;
            if (! is_string($partText)) {
                return null;
            }

            $text .= $partText;
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function artifactUpdate(ExecutionEvent $event): array
    {
        $update = [
            'taskId'    => $event->taskId,
            'contextId' => $event->contextId,
            'artifact'  => $event->artifact,
            'lastChunk' => $event->artifactLastChunk ?? ! $event->artifactAppend,
        ];

        if ($event->artifactAppend) {
            $update['append'] = true;
        }

        return $update;
    }
}
