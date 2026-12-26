<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class TaskStatusUpdateEventJsonCodec
{
    public static function encode(TaskStatusUpdateEvent $e): array
    {
        $out = [
            'taskId' => $e->taskId,
            'contextId' => $e->contextId,
            'status' => TaskStatusJsonCodec::encode($e->status),
        ];
        if ($e->metadata !== null) {
            $out['metadata'] = $e->metadata;
        }
        return $out;
    }

    public static function decode(array $data): TaskStatusUpdateEvent
    {
        return new TaskStatusUpdateEvent(
            taskId: (string)($data['taskId'] ?? ''),
            contextId: (string)($data['contextId'] ?? ''),
            status: TaskStatusJsonCodec::decode(is_array($data['status'] ?? null) ? $data['status'] : []),
            metadata: array_key_exists('metadata', $data) ? $data['metadata'] : null,
        );
    }
}
