<?php

declare(strict_types=1);

namespace A2aForge\Core;

use DomainException;

use function sprintf;

/**
 * CORE domain exception for a state transition the §2 matrix forbids.
 * Thrown by {@see TaskState::assertCanTransitionTo()} and the retyped
 * {@see TaskRecord}; never a host kernel exception.
 */
final class InvalidStateTransitionException extends DomainException
{
    public function __construct(
        public readonly TaskState $from,
        public readonly TaskState $to,
    ) {
        parent::__construct(sprintf(
            'Illegal task state transition %s -> %s.',
            $from->value,
            $to->value,
        ));
    }
}
