<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\ArtifactJsonCodec;
use A2aForge\Core\MessageJsonCodec;
use A2aForge\Core\PartJsonCodec;
use A2aForge\Core\TaskJsonCodec;
use A2aForge\Core\TaskState;
use A2aForge\Core\TaskStatusJsonCodec;
use A2aForge\Core\TextPart;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JsonCodecForwardCompatibilityTest extends TestCase
{
    #[Test]
    public function messageCodecIgnoresUnknownFields(): void
    {
        $data = [
            'messageId' => 'msg-1',
            'role' => 'ROLE_USER',
            'parts' => [['text' => 'hello']],
            'unknownField' => 'should be ignored',
            'futureExtension' => ['nested' => true],
        ];

        $message = MessageJsonCodec::decode($data);

        self::assertSame('msg-1', $message->messageId);
        self::assertSame('ROLE_USER', $message->role->value);
        self::assertCount(1, $message->parts);
        self::assertSame('hello', ($message->parts[0] instanceof TextPart) ? $message->parts[0]->text : null);
    }

    #[Test]
    public function taskCodecIgnoresUnknownFields(): void
    {
        $data = [
            'id' => 'task-1',
            'status' => ['state' => 'TASK_STATE_COMPLETED'],
            'unknownField' => 'ignored',
            'futureField' => 42,
        ];

        $task = TaskJsonCodec::decode($data);

        self::assertSame('task-1', $task->id);
        self::assertSame(TaskState::Completed, $task->status->state);
    }

    #[Test]
    public function partCodecIgnoresUnknownFields(): void
    {
        $data = [
            'text' => 'hello',
            'unknownField' => 'ignored',
            'futureMetadata' => ['x' => 1],
        ];

        $part = PartJsonCodec::decode($data);

        self::assertInstanceOf(TextPart::class, $part);
        self::assertSame('hello', $part->text);
    }

    #[Test]
    public function artifactCodecIgnoresUnknownFields(): void
    {
        $data = [
            'artifactId' => 'art-1',
            'parts' => [['text' => 'content']],
            'unknownField' => 'ignored',
            'futureExtension' => true,
        ];

        $artifact = ArtifactJsonCodec::decode($data);

        self::assertSame('art-1', $artifact->artifactId);
        self::assertCount(1, $artifact->parts);
    }

    #[Test]
    public function taskStatusCodecIgnoresUnknownFields(): void
    {
        $data = [
            'state' => 'TASK_STATE_WORKING',
            'unknownField' => 'ignored',
            'futureTimestamp' => '2026-01-01T00:00:00Z',
        ];

        $status = TaskStatusJsonCodec::decode($data);

        self::assertSame(TaskState::Working, $status->state);
        self::assertNull($status->timestamp);
    }

    #[Test]
    public function nestedUnknownFieldsInMessageAreIgnored(): void
    {
        $data = [
            'messageId' => 'msg-2',
            'role' => 'ROLE_AGENT',
            'parts' => [
                ['text' => 'reply', 'unknownPartField' => 'ignored'],
            ],
            'metadata' => ['key' => 'value', 'unknownMeta' => 'ignored'],
        ];

        $message = MessageJsonCodec::decode($data);

        self::assertSame('msg-2', $message->messageId);
        self::assertCount(1, $message->parts);
        self::assertSame('reply', ($message->parts[0] instanceof TextPart) ? $message->parts[0]->text : null);
    }

    #[Test]
    public function nestedUnknownFieldsInTaskAreIgnored(): void
    {
        $data = [
            'id' => 'task-2',
            'status' => [
                'state' => 'TASK_STATE_COMPLETED',
                'unknownStatusField' => 'ignored',
            ],
            'artifacts' => [
                [
                    'artifactId' => 'art-2',
                    'parts' => [['text' => 'data', 'unknownPartField' => 'ignored']],
                    'unknownArtifactField' => 'ignored',
                ],
            ],
            'unknownTaskField' => 'ignored',
        ];

        $task = TaskJsonCodec::decode($data);

        self::assertSame('task-2', $task->id);
        self::assertSame(TaskState::Completed, $task->status->state);
        self::assertCount(1, $task->artifacts);
        self::assertSame('art-2', $task->artifacts[0]->artifactId);
    }
}
