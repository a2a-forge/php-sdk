<?php

declare(strict_types=1);

namespace A2aForge\Core;

use A2aForge\Core\PartJsonCodec;

final class Message
{
    public readonly string $messageId;
    public readonly Role $role;
    /** @var Part[] */
    public readonly array $parts;
    public readonly ?string $contextId;
    public readonly ?string $taskId;
    public readonly ?array $metadata;
    public readonly array $extensions;
    public readonly array $referenceTaskIds;

    /**
     * @param Part[]|array<int, array<string, mixed>> $parts
     */
    public function __construct(
        string $messageId,
        Role $role,
        array $parts,
        ?string $contextId = null,
        ?string $taskId = null,
        ?array $metadata = null,
        array $extensions = [],
        array $referenceTaskIds = [],
    ) {
        $normalized = [];
        foreach ($parts as $part) {
            if ($part instanceof Part) {
                $normalized[] = $part;
                continue;
            }
            /** @psalm-suppress RedundantConditionGivenDocblockType */
            if (is_array($part)) {
                $normalized[] = PartJsonCodec::decode($part);
            }
        }
        if ($normalized === []) {
            throw new \InvalidArgumentException('Message requires at least one part.');
        }

        $this->messageId = $messageId;
        $this->role = $role;
        $this->parts = $normalized;
        $this->contextId = $contextId;
        $this->taskId = $taskId;
        $this->metadata = $metadata;
        $this->extensions = $extensions;
        $this->referenceTaskIds = $referenceTaskIds;
    }

    public static function text(string $text, string $contextId, ?string $messageId = null, string $role = 'user'): self
    {
        $roleEnum = match (strtoupper($role)) {
            'AGENT', 'ROLE_AGENT' => Role::Agent,
            default => Role::User,
        };
        return new self(
            messageId: $messageId ?? self::newId(),
            role: $roleEnum,
            parts: [new TextPart($text)],
            contextId: $contextId,
        );
    }

    public function toArray(): array
    {
        return [
            'messageId' => $this->messageId,
            'contextId' => $this->contextId,
            'role' => $this->role->value,
            'parts' => array_map([PartJsonCodec::class, 'encode'], $this->parts),
            'metadata' => $this->metadata ?? [],
        ];
    }
    public function plainText(): string
    {
        $text = '';
        foreach ($this->parts as $part) {
            if ($part instanceof TextPart) {
                $text .= $part->text;
            }
        }
        return $text;
    }
    public static function newId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
