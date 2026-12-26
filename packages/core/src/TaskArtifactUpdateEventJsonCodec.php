<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class TaskArtifactUpdateEventJsonCodec
{
    public static function encode(TaskArtifactUpdateEvent $e): array
    {
        $out = [
            'taskId' => $e->taskId,
            'contextId' => $e->contextId,
            'artifact' => ArtifactJsonCodec::encode($e->artifact),
        ];
        if ($e->append !== null) {
            $out['append'] = $e->append;
        }
        if ($e->lastChunk !== null) {
            $out['lastChunk'] = $e->lastChunk;
        }
        if ($e->metadata !== null) {
            $out['metadata'] = $e->metadata;
        }
        return $out;
    }

    public static function decode(array $data): TaskArtifactUpdateEvent
    {
        return new TaskArtifactUpdateEvent(
            taskId: (string)($data['taskId'] ?? ''),
            contextId: (string)($data['contextId'] ?? ''),
            artifact: ArtifactJsonCodec::decode(is_array($data['artifact'] ?? null) ? $data['artifact'] : []),
            append: array_key_exists('append', $data) ? (bool)$data['append'] : null,
            lastChunk: array_key_exists('lastChunk', $data) ? (bool)$data['lastChunk'] : null,
            metadata: array_key_exists('metadata', $data) ? $data['metadata'] : null,
        );
    }
}
