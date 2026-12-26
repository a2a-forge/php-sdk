<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\Artifact;
use A2aForge\Core\DataPart;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\Part;
use A2aForge\Core\RawFilePart;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\UrlFilePart;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExecutionResultTypedResultTest extends TestCase
{
    #[Test]
    public function legacyConstructorCallRemainsValid(): void
    {
        $result = new ExecutionResult('task-1', 'ctx-1', TaskState::Completed);

        self::assertNull($result->messages);
        self::assertNull($result->artifacts);
        self::assertSame('', $result->text());
    }

    #[Test]
    public function preservesTypedMessagesAndArtifacts(): void
    {
        $message = new Message(
            messageId: 'm-1',
            role: Role::Agent,
            parts: [
                new TextPart('hello'),
                new RawFilePart('abc', null, null, 'text/plain'),
                new UrlFilePart('https://example.test/file', null, null, 'text/plain'),
                new DataPart(['x' => 1, 'y' => null]),
            ],
            contextId: 'ctx-1',
            taskId: 'task-1',
            metadata: ['a' => ['b' => 2]],
            extensions: ['ext-1'],
            referenceTaskIds: ['ref-1'],
        );

        $artifact = new Artifact(
            artifactId: 'artifact-1',
            parts: [new TextPart('result')],
            name: 'result',
            description: 'desc',
            metadata: ['m' => null],
            extensions: ['ext-2'],
        );

        $result = new ExecutionResult(
            taskId: 'task-1',
            contextId: 'ctx-1',
            state: TaskState::Completed,
            messages: [$message],
            artifacts: [$artifact],
        );

        self::assertSame([$message], $result->messages);
        self::assertSame([$artifact], $result->artifacts);
        self::assertSame('m-1', $result->messages[0]->messageId);
        self::assertSame('ext-1', $result->messages[0]->extensions[0]);
        self::assertTrue(array_key_exists('y', $result->messages[0]->parts[3]->data));
        self::assertNull($result->messages[0]->parts[3]->data['y']);
        self::assertSame('artifact-1', $result->artifacts[0]->artifactId);
        self::assertSame('result', $result->artifacts[0]->name);
        self::assertNull($result->artifacts[0]->metadata['m']);
    }
}
