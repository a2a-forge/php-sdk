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
