<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests;

use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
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
            [ExecutionEventType::StateChanged, A2aTaskState::Working, 'TASK_STATE_WORKING'],
            [ExecutionEventType::Working, A2aTaskState::Working, 'TASK_STATE_WORKING'],
            [ExecutionEventType::Completed, A2aTaskState::Completed, 'TASK_STATE_COMPLETED'],
            [ExecutionEventType::Failed, A2aTaskState::Failed, 'TASK_STATE_FAILED'],
            [ExecutionEventType::Canceled, A2aTaskState::Canceled, 'TASK_STATE_CANCELED'],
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
            message: new A2aMessage('t1', 'c1', [['text' => 'hello']], 'agent'),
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
            artifact: ['artifactId' => 'a1', 'parts' => []],
        ), $objects);

        self::assertSame(['artifactId' => 'a1', 'parts' => []], $frame['artifactUpdate']['artifact']);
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
            message: new A2aMessage('m1', 'c1', [['text' => 'foo'], ['text' => 'bar']], 'agent'),
        ), $objects);

        self::assertSame('foobar', $frame['artifactUpdate']['artifact']['parts'][0]['text']);
        self::assertArrayNotHasKey('message', $frame);
    }

    #[Test]
    public function fileOnlyMessageBecomesMessageFrameWithPartsVerbatim(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $filePart = ['file' => ['bytes' => 'aGVsbG8=', 'mimeType' => 'text/plain', 'name' => 'hello.txt']];
        $frame    = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new A2aMessage('m1', 'c1', [$filePart], 'agent'),
        ), $objects);

        self::assertArrayNotHasKey('artifactUpdate', $frame);
        self::assertSame([$filePart], $frame['message']['parts']);
        self::assertSame('m1', $frame['message']['messageId']);
        self::assertSame('ROLE_AGENT', $frame['message']['role']);
        self::assertSame('t1', $frame['message']['taskId']);
    }

    #[Test]
    public function dataOnlyMessageBecomesMessageFrameWithPartsVerbatim(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $dataPart = ['data' => ['key' => 'value', 'count' => 3]];
        $frame    = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new A2aMessage('m1', 'c1', [$dataPart], 'user'),
        ), $objects);

        self::assertSame([$dataPart], $frame['message']['parts']);
        self::assertSame('ROLE_USER', $frame['message']['role']);
    }

    #[Test]
    public function mixedMessageBecomesMessageFramePreservingEveryPart(): void
    {
        $translator = new StreamFrameTranslator();
        $objects    = new A2aObjectFactory();

        $parts = [
            ['text' => 'see attachments'],
            ['file' => ['url' => 'https://example.invalid/a.txt', 'mimeType' => 'text/plain']],
            ['data' => ['k' => 'v']],
        ];
        $frame = $translator->toFrame(new ExecutionEvent(
            't1',
            'c1',
            ExecutionEventType::Message,
            message: new A2aMessage('m1', 'c1', $parts, 'agent', ['origin' => 'test']),
        ), $objects);

        self::assertArrayNotHasKey('artifactUpdate', $frame);
        self::assertSame($parts, $frame['message']['parts']);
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
            message: new A2aMessage('m1', 'c1', [], 'agent'),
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
            artifact: ['artifactId' => 'a1', 'parts' => [['text' => 'chunk-1']]],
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
            artifact: ['artifactId' => 'a1', 'parts' => [['text' => 'chunk-2']]],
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
            artifact: ['artifactId' => 'a1', 'parts' => [['text' => 'part-1']]],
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
            new ExecutionEvent('t1', 'c1', ExecutionEventType::Message, message: new A2aMessage('t1', 'c1', [['text' => '']], 'agent')),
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
