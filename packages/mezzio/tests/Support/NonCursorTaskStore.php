<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Support;

use A2aForge\Core\A2aTaskState;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\InMemoryTaskStore;
use A2aForge\Core\TaskRecord;
use A2aForge\Core\TaskStoreInterface;
use Override;

/**
 * TaskStoreInterface-only decorator over the in-memory store:
 * deliberately does NOT implement the cursor-reader capability,
 * to prove streaming handlers degrade to UnsupportedOperation
 * instead of fabricating a tail.
 */
final class NonCursorTaskStore implements TaskStoreInterface
{
    public function __construct(
        private readonly InMemoryTaskStore $inner = new InMemoryTaskStore(),
    ) {
    }

    public function inner(): InMemoryTaskStore
    {
        return $this->inner;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[Override]
    public function create(string $taskId, string $contextId, string $agentId, string $input, ?string $messageId = null, array $metadata = []): void
    {
        $this->inner->create($taskId, $contextId, $agentId, $input, $messageId, $metadata);
    }

    #[Override]
    public function get(string $taskId): TaskRecord
    {
        return $this->inner->get($taskId);
    }

    #[Override]
    public function has(string $taskId): bool
    {
        return $this->inner->has($taskId);
    }

    /**
     * @return list<TaskRecord>
     */
    #[Override]
    public function all(int $limit = 50, string $after = ''): array
    {
        return $this->inner->all($limit, $after);
    }

    #[Override]
    public function saveResult(ExecutionResult $result, string $agentId): TaskRecord
    {
        return $this->inner->saveResult($result, $agentId);
    }

    #[Override]
    public function findByMessageId(string $messageId): ?TaskRecord
    {
        return $this->inner->findByMessageId($messageId);
    }

    #[Override]
    public function transition(string $taskId, A2aTaskState $next, string $text = '', ?string $error = null): TaskRecord
    {
        return $this->inner->transition($taskId, $next, $text, $error);
    }

    #[Override]
    public function appendEvent(string $taskId, ExecutionEvent $event): void
    {
        $this->inner->appendEvent($taskId, $event);
    }

    #[Override]
    public function appendDiagnostic(string $taskId, string $type, array $data): void
    {
        $this->inner->appendDiagnostic($taskId, $type, $data);
    }

    #[Override]
    public function claimNext(string $workerId, int $leaseSeconds = 60): ?TaskRecord
    {
        return $this->inner->claimNext($workerId, $leaseSeconds);
    }

    #[Override]
    public function heartbeat(string $taskId, string $workerId, int $leaseSeconds = 60): bool
    {
        return $this->inner->heartbeat($taskId, $workerId, $leaseSeconds);
    }

    #[Override]
    public function purgeExpiredTerminalTasks(int $retentionDays = 30): int
    {
        return $this->inner->purgeExpiredTerminalTasks($retentionDays);
    }

    #[Override]
    public function requestCancel(string $taskId): TaskRecord
    {
        return $this->inner->requestCancel($taskId);
    }

    #[Override]
    public function isCancelRequested(string $taskId): bool
    {
        return $this->inner->isCancelRequested($taskId);
    }
}
