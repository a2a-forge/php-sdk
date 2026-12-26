<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class ArtifactJsonCodec
{
    public static function encode(Artifact $a): array
    {
        $out = [
            'artifactId' => $a->artifactId,
            'parts' => array_map([PartJsonCodec::class, 'encode'], $a->parts),
        ];
        if ($a->name !== null) {
            $out['name'] = $a->name;
        }
        if ($a->description !== null) {
            $out['description'] = $a->description;
        }
        if ($a->metadata !== null) {
            $out['metadata'] = $a->metadata;
        }
        if ($a->extensions !== []) {
            $out['extensions'] = $a->extensions;
        }
        return $out;
    }

    public static function decode(array $data): Artifact
    {
        $parts = [];
        foreach ($data['parts'] ?? [] as $p) {
            $parts[] = PartJsonCodec::decode(is_array($p) ? $p : []);
        }
        return new Artifact(
            artifactId: (string)($data['artifactId'] ?? ''),
            parts: $parts,
            name: isset($data['name']) ? (string)$data['name'] : null,
            description: isset($data['description']) ? (string)$data['description'] : null,
            metadata: array_key_exists('metadata', $data) ? $data['metadata'] : null,
            extensions: array_values($data['extensions'] ?? []),
        );
    }
}
