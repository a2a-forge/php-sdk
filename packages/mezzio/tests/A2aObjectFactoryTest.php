<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests;

use A2aForge\Core\A2aError;
use A2aForge\Core\Artifact;
use A2aForge\Core\Message;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\TaskRecord;
use A2aForge\Mezzio\A2aObjectFactory;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;

final class A2aObjectFactoryTest extends TestCase
{
    private A2aObjectFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new A2aObjectFactory();
    }

    private function completedResult(string $text = 'the answer'): ExecutionResult
    {
        return new ExecutionResult(
            'task-1',
            'ctx-1',
            TaskState::Completed,
            messages: [Message::text($text, 'ctx-1', role: 'agent')],
        );
    }

    #[Test]
    public function completedResultBecomesAProtocolTask(): void
    {
        $task = $this->factory->taskFromExecutionResult(
            $this->completedResult(),
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );

        self::assertSame('task-1', $task['id']);
        self::assertSame('ctx-1', $task['contextId']);
        self::assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        self::assertSame('2026-01-01T00:00:00.000Z', $task['status']['timestamp']);
        self::assertSame('ROLE_AGENT', $task['status']['message']['role']);
        self::assertSame('the answer', $task['status']['message']['parts'][0]['text']);
    }

    #[Test]
    public function completedTaskCarriesTheResultAsArtifact(): void
    {
        $task = $this->factory->taskFromExecutionResult($this->completedResult());

        self::assertCount(1, $task['artifacts']);
        self::assertSame('task-1', $task['artifacts'][0]['artifactId']);
        self::assertSame('the answer', $task['artifacts'][0]['parts'][0]['text']);
    }

    #[Test]
    public function artifactsUseTheV10PartShapeWithoutKindDiscriminator(): void
    {
        $task = $this->factory->taskFromExecutionResult($this->completedResult('x'));

        $part = $task['artifacts'][0]['parts'][0];

        self::assertSame(['text'], array_keys($part));
        self::assertArrayNotHasKey('kind', $part);
    }

    #[Test]
    public function failedResultHasNoArtifactAndCarriesTheError(): void
    {
        $result = new ExecutionResult(
            'task-1',
            'ctx-1',
            TaskState::Failed,
            error: A2aError::internalError('kaputt'),
        );

        $task = $this->factory->taskFromExecutionResult($result);

        self::assertSame('TASK_STATE_FAILED', $task['status']['state']);
        self::assertSame('kaputt', $task['status']['message']['parts'][0]['text']);
        self::assertArrayNotHasKey('artifacts', $task);
    }

    #[Test]
    public function failedResultWithoutMessageFallsBackToGenericText(): void
    {
        $result = new ExecutionResult('task-1', 'ctx-1', TaskState::Failed);

        $task = $this->factory->taskFromExecutionResult($result);

        self::assertSame('Task failed.', $task['status']['message']['parts'][0]['text']);
    }

    #[Test]
    public function taskFromRecordBuildsTheResultArtifactDirectly(): void
    {
        $record = new TaskRecord(
            taskId: 'task-7',
            contextId: 'ctx-7',
            state: TaskState::Completed,
            agentId: 'test-agent',
            input: 'hello',
            text: 'the stored answer',
            updatedAt: '2026-01-01T00:00:00+00:00',
        );

        $task = $this->factory->taskFromRecord($record);

        self::assertSame('task-7', $task['id']);
        self::assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        self::assertSame('the stored answer', $task['status']['message']['parts'][0]['text']);
        self::assertSame('task-7', $task['artifacts'][0]['artifactId']);
        self::assertSame('result', $task['artifacts'][0]['name']);
        self::assertSame('the stored answer', $task['artifacts'][0]['parts'][0]['text']);
    }

    #[Test]
    public function taskFromRecordNormalizesNullOptionalArtifactFields(): void
    {
        $record = new TaskRecord(
            taskId: 'task-7',
            contextId: 'ctx-7',
            state: TaskState::Completed,
            agentId: 'test-agent',
            input: 'hello',
            text: 'the stored answer',
            updatedAt: '2026-01-01T00:00:00+00:00',
            artifacts: [new Artifact(
                artifactId: 'artifact-1',
                parts: [new TextPart('the stored answer')],
                description: null,
                metadata: null,
            )],
        );

        $task = $this->factory->taskFromRecord($record);

        self::assertArrayNotHasKey('description', $task['artifacts'][0]);
        self::assertArrayNotHasKey('metadata', $task['artifacts'][0]);
        self::assertArrayNotHasKey('filename', $task['artifacts'][0]['parts'][0]);
        self::assertArrayNotHasKey('mediaType', $task['artifacts'][0]['parts'][0]);
        self::assertArrayNotHasKey('metadata', $task['artifacts'][0]['parts'][0]);
    }

    #[Test]
    public function taskFromRecordCanOmitArtifacts(): void
    {
        $record = new TaskRecord(
            taskId: 'task-7',
            contextId: 'ctx-7',
            state: TaskState::Completed,
            agentId: 'test-agent',
            input: 'hello',
            text: 'the stored answer',
            updatedAt: '2026-01-01T00:00:00+00:00',
            artifacts: [new Artifact(
                artifactId: 'artifact-1',
                parts: [new TextPart('the stored answer')],
            )],
        );

        $task = $this->factory->taskFromRecord($record, includeArtifacts: false);

        self::assertArrayNotHasKey('artifacts', $task);
    }

    #[Test]
    public function taskFromExecutionResultNormalizesNullOptionalArtifactFields(): void
    {
        $result = new ExecutionResult(
            'task-1',
            'ctx-1',
            TaskState::Completed,
            messages: [Message::text('the answer', 'ctx-1', role: 'agent')],
            artifacts: [new Artifact(
                artifactId: 'artifact-1',
                parts: [new TextPart('the answer')],
                description: null,
                metadata: null,
            )],
        );

        $task = $this->factory->taskFromExecutionResult($result);

        self::assertArrayNotHasKey('description', $task['artifacts'][0]);
        self::assertArrayNotHasKey('metadata', $task['artifacts'][0]);
        self::assertArrayNotHasKey('filename', $task['artifacts'][0]['parts'][0]);
        self::assertArrayNotHasKey('mediaType', $task['artifacts'][0]['parts'][0]);
    }

    #[Test]
    public function initialTaskIsInSubmittedState(): void
    {
        $task = $this->factory->initialTask('task-9', 'ctx-9');

        self::assertSame('task-9', $task['id']);
        self::assertSame('ctx-9', $task['contextId']);
        self::assertSame('TASK_STATE_SUBMITTED', $task['status']['state']);
    }

    #[Test]
    public function statusUpdateCarriesTaskAndContext(): void
    {
        $update = $this->factory->statusUpdate('t', 'c', TaskState::Working);

        self::assertSame('t', $update['taskId']);
        self::assertSame('c', $update['contextId']);
        self::assertSame('TASK_STATE_WORKING', $update['status']['state']);
        self::assertArrayHasKey('timestamp', $update['status']);
        // No non-spec 'final' flag on statusUpdate (spec 4.2.1).
        self::assertArrayNotHasKey('final', $update);
    }

    #[Test]
    public function timestampUsesIso8601WithMilliseconds(): void
    {
        $update = $this->factory->statusUpdate(
            't',
            'c',
            TaskState::Working,
            new DateTimeImmutable('2026-02-03T04:05:06Z'),
        );

        self::assertSame('2026-02-03T04:05:06.000Z', $update['status']['timestamp']);
    }

    #[Test]
    public function messageIdsAreUnique(): void
    {
        $a = $this->factory->agentMessage('c', 't', 'x');
        $b = $this->factory->agentMessage('c', 't', 'x');

        self::assertNotSame($a['messageId'], $b['messageId']);
    }

    #[Test]
    public function extractsTextFromMessage(): void
    {
        $text = $this->factory->textFromMessage([
            'parts' => [['text' => 'part one'], ['text' => ' and two']],
        ]);

        self::assertSame('part one and two', $text);
    }

    #[Test]
    public function ignoresNonArrayParts(): void
    {
        $text = $this->factory->textFromMessage(['parts' => ['nope', ['text' => 'yes']]]);

        self::assertSame('yes', $text);
    }

    #[Test]
    public function rejectsMessageWithoutParts(): void
    {
        $this->expectException(A2aError::class);
        $this->expectExceptionMessage('non-empty "parts"');
        $this->factory->textFromMessage(['parts' => []]);
    }

    #[Test]
    public function rejectsNonTextParts(): void
    {
        $this->expectException(A2aError::class);
        $this->expectExceptionMessage('Unsupported part type');
        $this->factory->textFromMessage(['parts' => [['raw' => 'aGk=', 'mediaType' => 'image/png']]]);
    }

    #[Test]
    public function rejectsBlankText(): void
    {
        $this->expectException(A2aError::class);
        $this->expectExceptionMessage('must not be empty');
        $this->factory->textFromMessage(['parts' => [['text' => '   ']]]);
    }
}
