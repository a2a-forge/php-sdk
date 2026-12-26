<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class MessageJsonCodec
{
    public static function encode(Message $m): array
    {
        $out = [
            'messageId' => $m->messageId,
            'role' => $m->role->value,
            'parts' => array_map([PartJsonCodec::class, 'encode'], $m->parts),
        ];
        if ($m->contextId !== null) {
            $out['contextId'] = $m->contextId;
        }
        if ($m->taskId !== null) {
            $out['taskId'] = $m->taskId;
        }
        if ($m->metadata !== null) {
            $out['metadata'] = $m->metadata;
        }
        if ($m->extensions !== []) {
            $out['extensions'] = $m->extensions;
        }
        if ($m->referenceTaskIds !== []) {
            $out['referenceTaskIds'] = $m->referenceTaskIds;
        }
        return $out;
    }

    public static function decode(array $data): Message
    {
        $parts = [];
        foreach ($data['parts'] ?? [] as $p) {
            $parts[] = PartJsonCodec::decode(is_array($p) ? $p : []);
        }
        return new Message(
            messageId: (string)($data['messageId'] ?? ''),
            role: Role::from(strtoupper((string)($data['role'] ?? 'ROLE_UNSPECIFIED'))),
            parts: $parts,
            contextId: isset($data['contextId']) ? (string)$data['contextId'] : null,
            taskId: isset($data['taskId']) ? (string)$data['taskId'] : null,
            metadata: array_key_exists('metadata', $data) ? $data['metadata'] : null,
            extensions: array_values($data['extensions'] ?? []),
            referenceTaskIds: array_values($data['referenceTaskIds'] ?? []),
        );
    }
}
