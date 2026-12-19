<?php

declare(strict_types=1);

namespace A2aForge\Core;

use DomainException;

use function sprintf;

/**
 * CORE domain exception for the routing invariant (E2 §3): a service must
 * never execute a record belonging to another agent. Thrown by
 * {@see TaskExecutionService::executeRecord()} /
 * {@see TaskExecutionService::resumeRecord()} on entry, before any store
 * write or executor invocation.
 */
final class AgentMismatchException extends DomainException
{
    public function __construct(
        public readonly string $recordAgentId,
        public readonly string $serviceAgentId,
        public readonly string $taskId,
    ) {
        parent::__construct(sprintf(
            'Task "%s" belongs to agent "%s", not to this service\'s agent "%s".',
            $taskId,
            $recordAgentId,
            $serviceAgentId,
        ));
    }
}
