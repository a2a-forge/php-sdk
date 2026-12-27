<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests;

use A2aForge\Core\Artifact;
use A2aForge\Core\DataPart;
use A2aForge\Core\Message;
use A2aForge\Core\PartJsonCodec;
use A2aForge\Core\RawFilePart;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\UrlFilePart;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Mezzio\StreamFrameTranslator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The native StreamFrameTranslator renders exactly one statusUpdate or
 * artifactUpdate frame per carrying event, and null for events that
 * carry no frame.
 */
final class StreamFrameTranslatorTest extends TestCase
{
    #[Test]
    public function stateEventsBecomeStatusUpdates(): void
    {
        $translator = new StreamFrameTranslator();
        $cases = [
            [ExecutionEventType::StateChanged, TaskState::Working, 'TASK_STATE_WORKING'],
            [ExecutionEventType::Working, TaskState::Working, 'TASK_STATE_WORKING'],
            [ExecutionEventType::Completed, TaskState::Completed, 'TASK_STATE_COMPLETED'],
            [ExecutionEventType::Failed, TaskState::Failed, 'TASK_STATE_FAILED'],
            [ExecutionEventType::Canceled, TaskState::Canceled, 'TASK_STATE_CANCELED'],
        ];

        foreach ($cases as [$type, $state, $expected]) {
            $frame = $translator->toFrame(new ExecutionEvent('t1', 'c1', $type, state: $state));

            self::assertSame($expected, $frame['statusUpdate']['status']['state'], $type->value);
            self::assertSame('t1', $frame['statusUpdate']['taskId']);
            self::assertSame('c1', $frame['statusUpdate']['contextId']);
        }
    }

    #[Test]
    public function messageEventsBecomeStatusUpdatesWithMessage(): void
    {
        $translator = new StreamFrameTranslator();
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('t1', Role::Agent, [['text' => 'hello']], 'c1'),
        ));

        self::assertSame('TASK_STATE_WORKING', $frame['statusUpdate']['status']['state']);
        self::assertSame('hello', $frame['statusUpdate']['status']['message']['parts'][0]['text']);
        self::assertSame('t1', $frame['statusUpdate']['taskId']);
        self::assertSame('c1', $frame['statusUpdate']['contextId']);
    }

    #[Test]
    public function artifactEventsPassThroughTheArtifact(): void
    {
        $translator = new StreamFrameTranslator();
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact('a1', [new TextPart('hello')], 'a1'),
        ));

        self::assertSame('a1', $frame['artifactUpdate']['artifact']['artifactId']);
        self::assertTrue($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function multipleTextPartsRemainStatusUpdate(): void
    {
        $translator = new StreamFrameTranslator();
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('m1', Role::Agent, [['text' => 'foo'], ['text' => 'bar']], 'c1'),
        ));

        self::assertArrayHasKey('statusUpdate', $frame);
        self::assertArrayNotHasKey('artifactUpdate', $frame);
        self::assertSame('TASK_STATE_WORKING', $frame['statusUpdate']['status']['state']);
        self::assertCount(2, $frame['statusUpdate']['status']['message']['parts']);
    }

    #[Test]
    public function fileOnlyMessageBecomesStatusUpdateWithPartsVerbatim(): void
    {
        $translator = new StreamFrameTranslator();
        $filePart = new RawFilePart('hello', null, 'hello.txt', 'text/plain');
        $frame    = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('m1', Role::Agent, [$filePart], 'c1', 't1'),
        ));

        self::assertArrayNotHasKey('artifactUpdate', $frame);
        self::assertSame([PartJsonCodec::encode($filePart)], $frame['statusUpdate']['status']['message']['parts']);
        self::assertSame('m1', $frame['statusUpdate']['status']['message']['messageId']);
        self::assertSame('ROLE_AGENT', $frame['statusUpdate']['status']['message']['role']);
        self::assertSame('t1', $frame['statusUpdate']['status']['message']['taskId']);
    }

    #[Test]
    public function dataOnlyMessageBecomesStatusUpdateWithPartsVerbatim(): void
    {
        $translator = new StreamFrameTranslator();
        $dataPart = new DataPart(['key' => 'value', 'count' => 3]);
        $frame    = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('m1', Role::User, [$dataPart], 'c1'),
        ));

        self::assertSame([PartJsonCodec::encode($dataPart)], $frame['statusUpdate']['status']['message']['parts']);
        self::assertSame('ROLE_USER', $frame['statusUpdate']['status']['message']['role']);
    }

    #[Test]
    public function mixedMessageBecomesStatusUpdatePreservingEveryPart(): void
    {
        $translator = new StreamFrameTranslator();
        $parts = [
            new TextPart('see attachments'),
            new UrlFilePart('https://example.invalid/a.txt', null, null, 'text/plain'),
            new DataPart(['k' => 'v']),
        ];
        $encodedParts = array_map([PartJsonCodec::class, 'encode'], $parts);
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('m1', Role::Agent, $parts, 'c1', null, ['origin' => 'test']),
        ));

        self::assertArrayNotHasKey('artifactUpdate', $frame);
        self::assertSame($encodedParts, $frame['statusUpdate']['status']['message']['parts']);
        self::assertSame(['origin' => 'test'], $frame['statusUpdate']['status']['message']['metadata']);
    }

    #[Test]
    public function messageWithoutPartsCarriesNoFrame(): void
    {
        $translator = new StreamFrameTranslator();
        self::assertNull($translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
        )));
    }

    #[Test]
    public function artifactAppendChunkEmitsAppendWithDerivedNonFinalLastChunk(): void
    {
        $translator = new StreamFrameTranslator();
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(artifactId: 'a1', parts: [new TextPart('chunk-1')]),
            artifactAppend: true,
        ));

        self::assertTrue($frame['artifactUpdate']['append']);
        self::assertFalse($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function artifactAppendFinalChunkEmitsAppendWithExplicitLastChunk(): void
    {
        $translator = new StreamFrameTranslator();
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(artifactId: 'a1', parts: [new TextPart('chunk-2')]),
            artifactAppend: true,
            artifactLastChunk: true,
        ));

        self::assertTrue($frame['artifactUpdate']['append']);
        self::assertTrue($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function explicitNonFinalCompleteArtifactKeepsItsLastChunkFlag(): void
    {
        $translator = new StreamFrameTranslator();
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(artifactId: 'a1', parts: [new TextPart('part-1')]),
            artifactLastChunk: false,
        ));

        self::assertArrayNotHasKey('append', $frame['artifactUpdate']);
        self::assertFalse($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function diagnosticAndEmptyEventsCarryNoFrame(): void
    {
        $translator = new StreamFrameTranslator();
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Diagnostic, metadata: ['raw_type' => 'checkpoint']),
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::StateChanged),
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Completed),
        ));
        self::assertNotNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Message, message: new Message('t1', Role::Agent, [['text' => '']], 'c1')),
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Message),
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::ArtifactUpdate),
        ));
    }
}
