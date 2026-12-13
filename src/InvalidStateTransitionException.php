<?php

declare(strict_types=1);

namespace A2aForge\Core;

use DomainException;

use function sprintf;

/**
 * CORE domain exception for a state transition the §2 matrix forbids.
 * Thrown by {@see A2aTaskState::assertCanTransitionTo()} and the retyped
 * {@see TaskRecord}; never a Mona kernel exception (closes audit F-12).
 */
final class InvalidStateTransitionException extends DomainException
{
    public function __construct(
        public readonly A2aTaskState $from,
        public readonly A2aTaskState $to,
    ) {
        parent::__construct(sprintf(
            'Illegal task state transition %s -> %s.',
            $from->value,
            $to->value,
        ));
    }
}
