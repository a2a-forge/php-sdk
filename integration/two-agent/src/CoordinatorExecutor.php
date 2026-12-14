<?php

declare(strict_types=1);

namespace A2aForge\Harness;

use A2aForge\Client\Protocol\AgentCardDiscovery;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Client\Protocol\JsonRpcA2aClient;
use A2aForge\Core\A2aError;
use A2aForge\Core\A2aMessage;
use A2aForge\Core\A2aTaskState;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

use function str_starts_with;
use function substr;
use function trim;

/**
 * Coordinator double: discovers the researcher over real HTTP, delegates
 * via the native protocol client with a wait budget, and propagates the
 * outcome as its own task result. This is the live delegation path the
 * harness exists to prove — no shared objects, no mocks.
 */
final class CoordinatorExecutor implements AgentExecutorInterface
{
    private const BUDGET_SECONDS = 20.0;

    public function __construct(
        private readonly ClientConfig $researcherConfig,
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    #[Override]
    public function execute(ExecutionRequest $request, ?ExecutionEventSink $events = null): ExecutionResult
    {
        $taskId    = $request->taskId ?? 'coordinator-task';
        $contextId = $request->message->contextId;
        $input     = trim($request->message->plainText());

        if (str_starts_with($input, 'delegate:')) {
            $input = trim(substr($input, 9));
        }

        $discovery = new AgentCardDiscovery($this->http, $this->requests);

        try {
            $card = $discovery->fetch($this->researcherConfig);
        } catch (Throwable) {
            $message = 'researcher discovery failed';

            return new ExecutionResult(
                $taskId,
                $contextId,
                A2aTaskState::Failed,
                [A2aMessage::text($message, $contextId)],
                error: A2aError::internalError($message),
            );
        }

        $client = new JsonRpcA2aClient($this->researcherConfig, $this->http, $this->requests, $this->streams);

        $remote = $client->sendMessage(
            new ExecutionRequest(A2aMessage::text($input, $contextId)),
            self::BUDGET_SECONDS,
        );

        if ($remote->state === A2aTaskState::Completed) {
            return new ExecutionResult(
                $taskId,
                $contextId,
                A2aTaskState::Completed,
                [A2aMessage::text('coordinator via ' . $card->name . ': ' . $remote->text(), $contextId)],
            );
        }

        $message = 'researcher failed (state ' . $remote->state->value . '): ' . $remote->text();

        return new ExecutionResult(
            $taskId,
            $contextId,
            A2aTaskState::Failed,
            [A2aMessage::text($message, $contextId)],
            error: A2aError::internalError($message),
        );
    }
}
