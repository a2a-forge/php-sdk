<?php

declare(strict_types=1);

namespace A2aForge\Core;

final class PartJsonCodec
{
    public static function encode(Part $part): array
    {
        $out = [];
        if ($part instanceof TextPart) {
            $out['text'] = $part->text;
        } elseif ($part instanceof RawFilePart) {
            $out['raw'] = base64_encode($part->raw);
        } elseif ($part instanceof UrlFilePart) {
            $out['url'] = $part->url;
        } elseif ($part instanceof DataPart) {
            $out['data'] = $part->data;
        }
        if ($part->metadata !== null) {
            $out['metadata'] = $part->metadata;
        }
        if ($part->filename !== null) {
            $out['filename'] = $part->filename;
        }
        if ($part->mediaType !== null) {
            $out['mediaType'] = $part->mediaType;
        }
        return $out;
    }

    public static function decode(array $data): Part
    {
        $selected = 0;
        $text = null;
        $raw = null;
        $url = null;
        $dataVal = null;
        $hasData = array_key_exists('data', $data);
        $hasText = array_key_exists('text', $data);
        $hasRaw = array_key_exists('raw', $data);
        $hasUrl = array_key_exists('url', $data);
        if ($hasText) {
            $selected++;
            $text = $data['text'];
        }
        if ($hasRaw) {
            $selected++;
            $raw = $data['raw'];
        }
        if ($hasUrl) {
            $selected++;
            $url = $data['url'];
        }
        if ($hasData) {
            $selected++;
            $dataVal = $data['data'];
        }
        if ($selected !== 1) {
            throw new \InvalidArgumentException('Part must contain exactly one of text/raw/url/data.');
        }
        $metadata = $data['metadata'] ?? null;
        $filename = $data['filename'] ?? null;
        $mediaType = $data['mediaType'] ?? null;
        if ($hasText) {
            return new TextPart((string)$text, is_array($metadata) || $metadata instanceof \stdClass ? $metadata : null, is_string($filename) ? $filename : null, is_string($mediaType) ? $mediaType : null);
        }
        if ($hasRaw) {
            $decoded = base64_decode((string)$raw, true);
            if ($decoded === false) {
                throw new \InvalidArgumentException('Invalid base64.');
            }
            return new RawFilePart($decoded, is_array($metadata) || $metadata instanceof \stdClass ? $metadata : null, is_string($filename) ? $filename : null, is_string($mediaType) ? $mediaType : null);
        }
        if ($hasUrl) {
            return new UrlFilePart((string)$url, is_array($metadata) || $metadata instanceof \stdClass ? $metadata : null, is_string($filename) ? $filename : null, is_string($mediaType) ? $mediaType : null);
        }
        return new DataPart($dataVal, is_array($metadata) || $metadata instanceof \stdClass ? $metadata : null, is_string($filename) ? $filename : null, is_string($mediaType) ? $mediaType : null);
    }
}
