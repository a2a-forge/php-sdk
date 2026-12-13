<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\A2aTaskState;
use A2aForge\Core\InvalidStateTransitionException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class A2aTaskStateTest extends TestCase
{
    #[Test]
    public function allNineStatesAreRepresented(): void
    {
        self::assertCount(9, A2aTaskState::cases());
    }

    #[Test]
    public function terminalValuesMatchTheSpecification(): void
    {
        self::assertSame([
            'TASK_STATE_COMPLETED',
            'TASK_STATE_FAILED',
            'TASK_STATE_CANCELED',
            'TASK_STATE_REJECTED',
        ], A2aTaskState::terminalValues());
    }

    #[Test]
    public function detectsTerminalStates(): void
    {
        self::assertTrue(A2aTaskState::Completed->isTerminal());
        self::assertTrue(A2aTaskState::Failed->isTerminal());
        self::assertTrue(A2aTaskState::Canceled->isTerminal());
        self::assertTrue(A2aTaskState::Rejected->isTerminal());

        self::assertFalse(A2aTaskState::Submitted->isTerminal());
        self::assertFalse(A2aTaskState::Working->isTerminal());
        self::assertFalse(A2aTaskState::InputRequired->isTerminal());
        self::assertFalse(A2aTaskState::AuthRequired->isTerminal());
        self::assertFalse(A2aTaskState::Unspecified->isTerminal());
    }

    #[Test]
    public function parsesValidProtocolValues(): void
    {
        self::assertSame(A2aTaskState::Working, A2aTaskState::fromProtocolValue('TASK_STATE_WORKING'));
        self::assertSame(A2aTaskState::Rejected, A2aTaskState::fromProtocolValue('TASK_STATE_REJECTED'));
        self::assertSame(A2aTaskState::AuthRequired, A2aTaskState::fromProtocolValue('TASK_STATE_AUTH_REQUIRED'));
    }

    #[Test]
    public function rejectsUnknownProtocolValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TASK_STATE_NOPE');
        A2aTaskState::fromProtocolValue('TASK_STATE_NOPE');
    }

    #[Test]
    public function rejectsUnspecifiedAsRequestValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TASK_STATE_UNSPECIFIED');
        A2aTaskState::fromProtocolValue('TASK_STATE_UNSPECIFIED');
    }

    #[Test]
    public function acceptedValuesExcludeUnspecified(): void
    {
        $accepted = A2aTaskState::acceptedValues();

        self::assertNotContains('TASK_STATE_UNSPECIFIED', $accepted);
        self::assertCount(8, $accepted);
        self::assertContains('TASK_STATE_AUTH_REQUIRED', $accepted);
    }

    /**
     * Normative E2 §2 matrix — all 81 (from, to) pairs. Terminals
     * (Completed/Failed/Canceled/Rejected) and Unspecified are absorbing;
     * Working self-append is legal; Rejected is reachable only
     * pre-Working (from Submitted).
     *
     * @return iterable<string, array{A2aTaskState, A2aTaskState, bool}>
     */
    public static function transitionMatrixProvider(): iterable
    {
        $allowed = [
            A2aTaskState::Submitted->value     => [
                A2aTaskState::Working,
                A2aTaskState::InputRequired,
                A2aTaskState::AuthRequired,
                A2aTaskState::Failed,
                A2aTaskState::Canceled,
                A2aTaskState::Rejected,
            ],
            A2aTaskState::Working->value       => [
                A2aTaskState::Working,
                A2aTaskState::InputRequired,
                A2aTaskState::AuthRequired,
                A2aTaskState::Completed,
                A2aTaskState::Failed,
                A2aTaskState::Canceled,
            ],
            A2aTaskState::InputRequired->value => [
                A2aTaskState::Working,
                A2aTaskState::AuthRequired,
                A2aTaskState::Completed,
                A2aTaskState::Failed,
                A2aTaskState::Canceled,
            ],
            A2aTaskState::AuthRequired->value  => [
                A2aTaskState::Working,
                A2aTaskState::InputRequired,
                A2aTaskState::Completed,
                A2aTaskState::Failed,
                A2aTaskState::Canceled,
            ],
            A2aTaskState::Completed->value     => [],
            A2aTaskState::Failed->value        => [],
            A2aTaskState::Canceled->value      => [],
            A2aTaskState::Rejected->value      => [],
            A2aTaskState::Unspecified->value   => [],
        ];

        foreach (A2aTaskState::cases() as $from) {
            foreach (A2aTaskState::cases() as $to) {
                yield $from->name . '->' . $to->name => [
                    $from,
                    $to,
                    \in_array($to, $allowed[$from->value], true),
                ];
            }
        }
    }

    #[Test]
    #[DataProvider('transitionMatrixProvider')]
    public function transitionMatrixMatchesTheNormativeTable(A2aTaskState $from, A2aTaskState $to, bool $expected): void
    {
        self::assertSame($expected, $from->canTransitionTo($to), $from->name . '->' . $to->name);
        self::assertSame($expected, \in_array($to, $from->allowedTransitions(), true), $from->name . '->' . $to->name);

        if ($expected) {
            $from->assertCanTransitionTo($to);
        } else {
            $thrown = false;
            try {
                $from->assertCanTransitionTo($to);
            } catch (InvalidStateTransitionException $e) {
                $thrown = true;
                self::assertSame($from, $e->from);
                self::assertSame($to, $e->to);
            }

            self::assertTrue($thrown, $from->name . '->' . $to->name);
        }
    }
}
