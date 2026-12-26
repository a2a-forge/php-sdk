<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class TaskJsonCodec
{
    public static function encode(Task $t): array
    {
        $out = [
            'id' => $t->id,
            'status' => TaskStatusJsonCodec::encode($t->status),
        ];
        if ($t->contextId !== null) {
            $out['contextId'] = $t->contextId;
        }
        if ($t->artifacts !== []) {
            $out['artifacts'] = array_map([ArtifactJsonCodec::class, 'encode'], $t->artifacts);
        }
        if ($t->history !== []) {
            $out['history'] = array_map([MessageJsonCodec::class, 'encode'], $t->history);
        }
        if ($t->metadata !== null) {
            $out['metadata'] = $t->metadata;
        }
        return $out;
    }

    public static function decode(array $data): Task
    {
        $artifacts = [];
        foreach ($data['artifacts'] ?? [] as $a) {
            if (is_array($a)) {
                $artifacts[] = ArtifactJsonCodec::decode($a);
            }
        }
        $history = [];
        foreach ($data['history'] ?? [] as $m) {
            if (is_array($m)) {
                $history[] = MessageJsonCodec::decode($m);
            }
        }
        return new Task(
            id: (string)($data['id'] ?? ''),
            status: TaskStatusJsonCodec::decode(is_array($data['status'] ?? null) ? $data['status'] : []),
            contextId: isset($data['contextId']) ? (string)$data['contextId'] : null,
            artifacts: $artifacts,
            history: $history,
            metadata: array_key_exists('metadata', $data) ? $data['metadata'] : null,
        );
    }
}
