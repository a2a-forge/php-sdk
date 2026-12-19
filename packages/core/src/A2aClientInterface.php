<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * Native A2A client: core operations only (E1, D12).
 *
 * No transport construction details leak into this contract (no HTTP client
 * or PSR-17 factory getters); per-endpoint clients are built by factories.
 *
 * Timeout honesty: {@see $budgetSeconds} on sendMessage is a *wait budget*.
 * It is enforced by the transport only when the underlying HTTP client
 * implements {@see BoundedHttpClientInterface}; otherwise the remote work
 * continues after budget expiry and a non-terminal result carrying the task
 * handle is returned. A client-side timeout is never a task failure.
 */
interface A2aClientInterface
{
    public function sendMessage(ExecutionRequest $request, ?float $budgetSeconds = null): ExecutionResult;

    public function submitTask(ExecutionRequest $request, ?string $messageId = null): ExecutionResult;

    public function getTask(string $taskId, string $contextId): ExecutionResult;

    public function cancelTask(string $taskId, string $contextId): ExecutionResult;

    public function waitForTask(
        string $taskId,
        string $contextId,
        float $timeoutSeconds = 300.0,
        int $pollIntervalMs = 500,
    ): ExecutionResult;
}
