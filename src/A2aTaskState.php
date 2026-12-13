<?php

declare(strict_types=1);

namespace A2aForge\Core;

use InvalidArgumentException;

use function implode;
use function in_array;
use function sprintf;

/**
 * A2A task states (spec 4.1.3). Pure protocol vocabulary — no Mona kernel
 * types. The native->kernel mapping lives in the Mona adapter layer
 * (KernelStateMapper); REJECTED and AUTH_REQUIRED exist only here.
 */
enum A2aTaskState: string
{
    case Submitted     = 'TASK_STATE_SUBMITTED';
    case Working       = 'TASK_STATE_WORKING';
    case Completed     = 'TASK_STATE_COMPLETED';
    case Failed        = 'TASK_STATE_FAILED';
    case Canceled      = 'TASK_STATE_CANCELED';
    case InputRequired = 'TASK_STATE_INPUT_REQUIRED';
    case Rejected      = 'TASK_STATE_REJECTED';
    case AuthRequired  = 'TASK_STATE_AUTH_REQUIRED';
    case Unspecified   = 'TASK_STATE_UNSPECIFIED';

    /**
     * Terminal states per spec 4.1.3. A2A additionally defines REJECTED as
     * terminal, which the Mona runtime never produces.
     *
     * @return list<string>
     */
    public static function terminalValues(): array
    {
        return [
            self::Completed->value,
            self::Failed->value,
            self::Canceled->value,
            self::Rejected->value,
        ];
    }

    public function isTerminal(): bool
    {
        return in_array($this->value, self::terminalValues(), true);
    }

    /**
     * Parse a protocol value, excluding TASK_STATE_UNSPECIFIED which is not an
     * accepted request value.
     *
     * @throws InvalidArgumentException
     */
    public static function fromProtocolValue(string $value): self
    {
        $state = self::tryFrom($value);

        if ($state === null || $state === self::Unspecified) {
            throw new InvalidArgumentException(sprintf(
                'Unknown A2A task state "%s". Must be one of: %s',
                $value,
                implode(', ', self::acceptedValues()),
            ));
        }

        return $state;
    }

    /**
     * Accepted request values, excluding TASK_STATE_UNSPECIFIED.
     *
     * @return list<string>
     */
    public static function acceptedValues(): array
    {
        $values = [];
        foreach (self::cases() as $case) {
            if ($case !== self::Unspecified) {
                $values[] = $case->value;
            }
        }

        return $values;
    }

    /**
     * Legal transition targets per the E0 §5.3 matrix (E2 §2, normative):
     * Submitted may pause/fail/cancel/be rejected pre-Working; Working may
     * self-append or pause/complete/fail/cancel; InputRequired and
     * AuthRequired cross-resume and may complete; every terminal state is
     * absorbing; Unspecified has no edges in either direction.
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Submitted     => [self::Working, self::InputRequired, self::AuthRequired, self::Failed, self::Canceled, self::Rejected],
            self::Working       => [self::Working, self::InputRequired, self::AuthRequired, self::Completed, self::Failed, self::Canceled],
            self::InputRequired => [self::Working, self::AuthRequired, self::Completed, self::Failed, self::Canceled],
            self::AuthRequired  => [self::Working, self::InputRequired, self::Completed, self::Failed, self::Canceled],
            self::Completed, self::Failed, self::Canceled, self::Rejected, self::Unspecified => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    /**
     * @throws InvalidStateTransitionException
     */
    public function assertCanTransitionTo(self $next): void
    {
        if (! $this->canTransitionTo($next)) {
            throw new InvalidStateTransitionException($this, $next);
        }
    }
}
