<?php

declare(strict_types=1);

namespace A2aForge\Client\Tests;

use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\TaskState;
use A2aForge\Client\Protocol\StreamFrameDecoder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StreamFrameDecoderTest extends TestCase
{
    private function statusFrame(string $state, bool $final = false, array $extra = []): array
    {
        return [
            'statusUpdate' => array_merge([
                'taskId' => 't-1',
                'contextId' => 'c-1',
                'status'   => array_merge(['state' => $state], $extra),
                'final'    => $final,
            ]),
        ];
    }

    private function taskFrame(string $state, array $extra = []): array
    {
        return [
            'task' => array_merge([
                'id'        => 't-1',
                'contextId' => 'c-1',
                'status'    => array_merge(['state' => $state], $extra),
                'artifacts' => [],
            ]),
        ];
    }

    #[Test]
    public function taskFrameUpdatesSnapshotOnlyNoSinkEvent(): void
    {
        $decoder = new StreamFrameDecoder();
        $event   = $decoder->apply($this->taskFrame(TaskState::Submitted->value));

        self::assertNull($event);
        self::assertFalse($decoder->isTerminal());
        self::assertSame(TaskState::Submitted, $decoder->lastResult()->state);
        self::assertFalse($decoder->lastResult()->isTerminal());
    }

    #[Test]
    public function terminalTaskFrameMarksDecoderTerminal(): void
    {
        $decoder = new StreamFrameDecoder();
        $decoder->apply($this->taskFrame(TaskState::Submitted->value));
        $event   = $decoder->apply($this->statusFrame(TaskState::Completed->value));

        self::assertInstanceOf(ExecutionEvent::class, $event);
        self::assertSame(ExecutionEventType::StateChanged, $event->type);
        self::assertSame(TaskState::Completed, $event->state);
        self::assertTrue($decoder->isTerminal());
        self::assertTrue($decoder->lastResult()->isTerminal());
    }

    #[Test]
    public function finalTrueWithNonTerminalStateDoesNotMarkTerminal(): void
    {
        // `final=true` on a non-terminal state is contradictory: it must
        // not be misclassified as completion.
        $decoder = new StreamFrameDecoder();
        $event   = $decoder->apply($this->statusFrame(TaskState::Working->value, final: true));

        self::assertInstanceOf(ExecutionEvent::class, $event);
        self::assertSame(TaskState::Working, $event->state);
        self::assertFalse($decoder->isTerminal());
        self::assertSame(TaskState::Working, $decoder->lastResult()->state);
    }

    #[Test]
    public function nonTerminalStateDoesNotMarkTerminal(): void
    {
        $decoder = new StreamFrameDecoder();
        $decoder->apply($this->statusFrame(TaskState::Working->value));

        self::assertFalse($decoder->isTerminal());
        self::assertSame(TaskState::Working, $decoder->lastResult()->state);
    }

    #[Test]
    public function failedAndCanceledAreDistinctTerminalStates(): void
    {
        foreach ([TaskState::Failed->value, TaskState::Canceled->value] as $state) {
            $decoder = new StreamFrameDecoder();
            $event   = $decoder->apply($this->statusFrame($state));

            self::assertTrue($decoder->isTerminal(), $state . ' must be terminal');
            self::assertSame($state, $decoder->lastResult()->state->value);
            self::assertSame($state, $event->state->value);
        }
    }

    #[Test]
    public function multipleMutuallyExclusivePayloadsAreRejected(): void
    {
        $decoder = new StreamFrameDecoder();
        $frame   = [
            'task'         => ['id' => 't-1', 'contextId' => 'c-1', 'status' => ['state' => TaskState::Submitted->value]],
            'statusUpdate' => ['taskId' => 't-1', 'contextId' => 'c-1', 'status' => ['state' => TaskState::Working->value]],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mutually exclusive');
        $decoder->apply($frame);
    }

    #[Test]
    public function emptyFrameIsRejected(): void
    {
        $decoder = new StreamFrameDecoder();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Empty stream frame');
        $decoder->apply([]);
    }

    #[Test]
    public function unknownOnlyFrameIsIgnoredForwardCompatibly(): void
    {
        $decoder = new StreamFrameDecoder();

        self::assertNull($decoder->apply(['foo' => 'bar']));
        self::assertNull($decoder->lastResult());
        self::assertFalse($decoder->isTerminal());
    }

    #[Test]
    public function nonArrayRecognizedKeyIsIgnored(): void
    {
        $decoder = new StreamFrameDecoder();

        // `task` present but not an array is not a recognized payload.
        self::assertNull($decoder->apply(['task' => 'not-an-array']));
        self::assertNull($decoder->lastResult());
    }

    #[Test]
    public function streamEndingWithoutTerminalStateIsStillRunning(): void
    {
        $decoder = new StreamFrameDecoder();
        $decoder->apply($this->statusFrame(TaskState::Working->value));

        self::assertFalse($decoder->isTerminal());
        self::assertSame(TaskState::Working, $decoder->lastResult()->state);
    }

    #[Test]
    public function artifactUpdateAppendMergesPartsById(): void
    {
        $decoder = new StreamFrameDecoder();
        $decoder->apply([
            'artifactUpdate' => [
                'taskId'    => 't-1',
                'contextId' => 'c-1',
                'artifact'  => ['artifactId' => 'a-1', 'parts' => [['text' => 'chunk1']]],
                'append'    => true,
            ],
        ]);
        $event = $decoder->apply([
            'artifactUpdate' => [
                'taskId'    => 't-1',
                'contextId' => 'c-1',
                'artifact'  => ['artifactId' => 'a-1', 'parts' => [['text' => 'chunk2']]],
                'append'    => true,
            ],
        ]);

        self::assertInstanceOf(ExecutionEvent::class, $event);
        $result = $decoder->lastResult();
        self::assertSame(['chunk1chunk2'], array_map(
            static fn (Message $m): string => $m->plainText(),
            $result->messages,
        ));
    }

    #[Test]
    public function artifactUpdateWithoutArtifactIsRejected(): void
    {
        $decoder = new StreamFrameDecoder();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('without artifact');
        $decoder->apply(['artifactUpdate' => ['taskId' => 't-1', 'contextId' => 'c-1']]);
    }

    #[Test]
    public function messageFrameBecomesMessageEvent(): void
    {
        $decoder = new StreamFrameDecoder();
        $event  = $decoder->apply([
            'message' => [
                'messageId' => 'm-1',
                'contextId' => 'c-1',
                'role'      => 'ROLE_AGENT',
                'parts'     => [['text' => 'hi']],
                'taskId'    => 't-1',
            ],
        ]);

        self::assertInstanceOf(ExecutionEvent::class, $event);
        self::assertSame(ExecutionEventType::Message, $event->type);
        self::assertSame('hi', $event->message->plainText());
        self::assertSame('ROLE_AGENT', $event->message->role->value);
        self::assertSame('t-1', $decoder->taskId);
    }

    #[Test]
    public function statusUpdateWithNonStringStateMapsToFailedUnmapped(): void
    {
        $decoder = new StreamFrameDecoder();
        $event   = $decoder->apply($this->statusFrame('bogus-state'));

        self::assertSame(TaskState::Failed, $event->state);
        self::assertSame(true, ($event->metadata['a2a.state_unmapped'] ?? false));
        self::assertStringContainsString('bogus', $event->metadata['a2a.remote_state_raw'] ?? '');
    }

    #[Test]
    public function missingStateMapsToFailedUnmapped(): void
    {
        $decoder = new StreamFrameDecoder();
        $event   = $decoder->apply([
            'statusUpdate' => ['taskId' => 't-1', 'contextId' => 'c-1', 'status' => []],
        ]);

        self::assertSame(TaskState::Failed, $event->state);
        self::assertSame('<missing>', $event->metadata['a2a.remote_state_raw']);
    }
}
