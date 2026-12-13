<?php

declare(strict_types=1);

namespace A2aForge\Core;

use function array_values;
use function bin2hex;
use function chr;
use function is_array;
use function is_string;
use function ord;
use function random_bytes;
use function sprintf;
use function substr;

/**
 * Protocol-shaped A2A Message value object (E1 native contract, D7).
 *
 * Thin wrapper over the spec Message array shape: wire serialization stays
 * owned by the application-layer object factory during E1; this type exists
 * so execution contracts speak Message instead of raw input strings.
 */
final readonly class A2aMessage
{
    /**
     * @param list<array<string, mixed>> $parts
     * @param array<string, mixed>       $metadata
     */
    public function __construct(
        public string $messageId,
        public string $contextId,
        public array $parts = [],
        public string $role = 'user',
        public array $metadata = [],
    ) {
    }

    public static function text(string $text, string $contextId, ?string $messageId = null): self
    {
        return new self(
            $messageId ?? self::newId(),
            $contextId,
            [['text' => $text]],
        );
    }

    /**
     * @param array<string, mixed> $message
     */
    public static function fromArray(array $message): self
    {
        $parts    = $message['parts'] ?? [];
        $metadata = $message['metadata'] ?? [];

        return new self(
            is_string($message['messageId'] ?? null) ? $message['messageId'] : self::newId(),
            is_string($message['contextId'] ?? null) ? $message['contextId'] : '',
            is_array($parts) ? array_values($parts) : [],
            is_string($message['role'] ?? null) && $message['role'] !== '' ? $message['role'] : 'user',
            is_array($metadata) ? $metadata : [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'messageId' => $this->messageId,
            'contextId' => $this->contextId,
            'role'      => $this->role,
            'parts'     => $this->parts,
            'metadata'  => $this->metadata,
        ];
    }

    /**
     * Random UUIDv4. Native contracts carry no Ramsey dependency (E1
     * boundary): ids are opaque strings at this layer.
     */
    public static function newId(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex      = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    /**
     * Text of the first text part, or '' when the message carries none.
     * Convenience for Mona adapters; never the canonical representation.
     */
    public function plainText(): string
    {
        foreach ($this->parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                return $part['text'];
            }
        }

        return '';
    }
}
