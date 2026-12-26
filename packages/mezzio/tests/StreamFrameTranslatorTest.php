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
use A2aForge\Mezzio\A2aObjectFactory;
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
        $objects    = new A2aObjectFactory();

        $cases = [
            [ExecutionEventType::StateChanged, TaskState::Working, 'TASK_STATE_WORKING'],
            [ExecutionEventType::Working, TaskState::Working, 'TASK_STATE_WORKING'],
            [ExecutionEventType::Completed, TaskState::Completed, 'TASK_STATE_COMPLETED'],
            [ExecutionEventType::Failed, TaskState::Failed, 'TASK_STATE_FAILED'],
            [ExecutionEventType::Canceled, TaskState::Canceled, 'TASK_STATE_CANCELED'],
        ];

        foreach ($cases as [$type, $state, $expected]) {
            $frame = $translator->toFrame(new ExecutionEvent('t1', 'c1', $type, state: $state), $objects);

            self::assertSame($expected, $frame['statusUpdate']['status']['state'], $type->value);
            self::assertSame('t1', $frame['statusUpdate']['taskId']);
            self::assertSame('c1', $frame['statusUpdate']['contextId']);
        }
    }

    #[Test]
    public function messageEventsBecomeArtifactUpdates(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('t1', Role::Agent, [['text' => 'hello']], 'c1'),
        ), $objects);

        self::assertSame('hello', $frame['artifactUpdate']['artifact']['parts'][0]['text']);
        self::assertSame('assistant', $frame['artifactUpdate']['artifact']['name']);
        self::assertTrue($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function artifactEventsPassThroughTheArtifact(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact('a1', [new TextPart('hello')], 'a1'),
        ), $objects);

        self::assertSame('a1', $frame['artifactUpdate']['artifact']['artifactId']);
        self::assertTrue($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function multipleTextPartsAreConcatenatedIntoTheAssistantArtifact(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('m1', Role::Agent, [['text' => 'foo'], ['text' => 'bar']], 'c1'),
        ), $objects);

        self::assertSame('foobar', $frame['artifactUpdate']['artifact']['parts'][0]['text']);
        self::assertArrayNotHasKey('message', $frame);
    }

    #[Test]
    public function fileOnlyMessageBecomesMessageFrameWithPartsVerbatim(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $filePart = new RawFilePart('hello', null, 'hello.txt', 'text/plain');
        $frame    = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('m1', Role::Agent, [$filePart], 'c1', 't1'),
        ), $objects);

        self::assertArrayNotHasKey('artifactUpdate', $frame);
        self::assertSame([PartJsonCodec::encode($filePart)], $frame['message']['parts']);
        self::assertSame('m1', $frame['message']['messageId']);
        self::assertSame('ROLE_AGENT', $frame['message']['role']);
        self::assertSame('t1', $frame['message']['taskId']);
    }

    #[Test]
    public function dataOnlyMessageBecomesMessageFrameWithPartsVerbatim(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $dataPart = new DataPart(['key' => 'value', 'count' => 3]);
        $frame    = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new Message('m1', Role::User, [$dataPart], 'c1'),
        ), $objects);

        self::assertSame([PartJsonCodec::encode($dataPart)], $frame['message']['parts']);
        self::assertSame('ROLE_USER', $frame['message']['role']);
    }

    #[Test]
    public function mixedMessageBecomesMessageFramePreservingEveryPart(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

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
        ), $objects);

        self::assertArrayNotHasKey('artifactUpdate', $frame);
        self::assertSame($encodedParts, $frame['message']['parts']);
        self::assertSame(['origin' => 'test'], $frame['message']['metadata']);
    }

    #[Test]
    public function messageWithoutPartsCarriesNoFrame(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        self::assertNull($translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
        ), $objects));
    }

    #[Test]
    public function artifactAppendChunkEmitsAppendWithDerivedNonFinalLastChunk(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(artifactId: 'a1', parts: [new TextPart('chunk-1')]),
            artifactAppend: true,
        ), $objects);

        self::assertTrue($frame['artifactUpdate']['append']);
        self::assertFalse($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function artifactAppendFinalChunkEmitsAppendWithExplicitLastChunk(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(artifactId: 'a1', parts: [new TextPart('chunk-2')]),
            artifactAppend: true,
            artifactLastChunk: true,
        ), $objects);

        self::assertTrue($frame['artifactUpdate']['append']);
        self::assertTrue($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function explicitNonFinalCompleteArtifactKeepsItsLastChunkFlag(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::ArtifactUpdate,
            artifact: new Artifact(artifactId: 'a1', parts: [new TextPart('part-1')]),
            artifactLastChunk: false,
        ), $objects);

        self::assertArrayNotHasKey('append', $frame['artifactUpdate']);
        self::assertFalse($frame['artifactUpdate']['lastChunk']);
    }

    #[Test]
    public function diagnosticAndEmptyEventsCarryNoFrame(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Diagnostic, metadata: ['raw_type' => 'checkpoint']),
            $objects,
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::StateChanged),
            $objects,
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Completed),
            $objects,
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Message, message: new Message('t1', Role::Agent, [['text' => '']], 'c1')),
            $objects,
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Message),
            $objects,
        ));
        self::assertNull($translator->toFrame(
            new ExecutionEvent('t1', 'c1', ExecutionEventType::ArtifactUpdate),
            $objects,
        ));
    }
}
