<?php

declare(strict_types=1);

namespace App\Agent;

use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\Artifact;
use A2aForge\Core\DataPart;
use A2aForge\Core\ExecutionEvent;
use A2aForge\Core\ExecutionEventSink;
use A2aForge\Core\ExecutionEventType;
use A2aForge\Core\ExecutionRequest;
use A2aForge\Core\ExecutionResult;
use A2aForge\Core\Message;
use A2aForge\Core\RawFilePart;
use A2aForge\Core\Role;
use A2aForge\Core\TaskState;
use A2aForge\Core\TextPart;
use A2aForge\Core\UrlFilePart;
use App\Llm\OllamaStreamRequest;
use App\Llm\StreamingLlmClientInterface;
use RuntimeException;

use function implode;
use function json_encode;
use function sprintf;
use function strlen;
use function trim;

final class DemoLlmAgentExecutor implements AgentExecutorInterface
{
    public function __construct(
        private readonly StreamingLlmClientInterface $llm,
        private readonly string $model,
    ) {
    }

    public function execute(
        ExecutionRequest $request,
        ?ExecutionEventSink $events = null,
    ): ExecutionResult {
        $taskId = $request->taskId
            ?? throw new RuntimeException(
                'The worker must provide a task id to the executor.',
            );

        $contextId = $request->message->contextId;
        $input     = $this->prepareInput($request);

        if ($input === '') {
            throw new RuntimeException(
                'The LLM executor received an empty input.',
            );
        }

        if ($events !== null) {
            if ($events->isCancelRequested()) {
                return $this->cancel($taskId, $contextId, $events);
            }

            $events->onEvent(new ExecutionEvent(
                taskId: $taskId,
                contextId: $contextId,
                type: ExecutionEventType::StateChanged,
                state: TaskState::Working,
            ));
        }

        $llmRequest = OllamaStreamRequest::chat(
            messages: [
                [
                    'role' => 'user',
                    'content' => $input,
                ],
            ],
            model: $this->model,
        );

        $reply = '';

        // LLM execution is independent of the presence of an event sink.
        foreach ($this->llm->chatStream($llmRequest) as $chunk) {
            if ($events !== null && $events->isCancelRequested()) {
                return $this->cancel($taskId, $contextId, $events);
            }

            if ($chunk->text !== '') {
                $reply .= $chunk->text;

                if ($events !== null) {
                    $events->onEvent(new ExecutionEvent(
                        taskId: $taskId,
                        contextId: $contextId,
                        type: ExecutionEventType::ArtifactUpdate,
                        artifact: new Artifact(
                            'demo-response',
                            [new TextPart($chunk->text)],
                        ),
                        artifactAppend: strlen($reply) > strlen($chunk->text),
                        artifactLastChunk: $chunk->done,
                    ));
                }
            }

            if ($chunk->done) {
                break;
            }
        }

        $reply = trim($reply);

        if ($reply === '') {
            throw new RuntimeException(
                'The LLM returned an empty response.',
            );
        }

        $message = new Message(
            Message::newId(),
            Role::Agent,
            [['text' => $reply]],
            $contextId,
        );

        $artifact = new Artifact(
            'demo-response',
            [new TextPart($reply)],
        );

        if ($events !== null) {
            $events->onEvent(new ExecutionEvent(
                taskId: $taskId,
                contextId: $contextId,
                type: ExecutionEventType::StateChanged,
                state: TaskState::Completed,
            ));
        }

        return new ExecutionResult(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Completed,
            messages: [$message],
            artifacts: [$artifact],
        );
    }

    private function prepareInput(ExecutionRequest $request): string
    {
        $parts = $request->message->parts ?? [];

        $textParts = [];
        $fileParts = [];
        $dataParts = [];

        foreach ($parts as $part) {
            if ($part instanceof TextPart) {
                $textParts[] = $part->text ?? '';
            } elseif ($part instanceof RawFilePart) {
                $fileParts[] = [
                    'name' => $part->filename ?? 'unnamed',
                    'mimeType' => $part->mediaType
                        ?? 'application/octet-stream',
                    'raw' => $part->raw,
                ];
            } elseif ($part instanceof UrlFilePart) {
                $fileParts[] = [
                    'name' => $part->filename ?? 'unnamed',
                    'url' => $part->url,
                    'mimeType' => $part->mediaType
                        ?? 'application/octet-stream',
                ];
            } elseif ($part instanceof DataPart) {
                $dataParts[] = $part->data;
            }
        }

        $textInput = implode(' ', $textParts);

        return trim(
            $textInput
            . $this->summarizeFileParts($fileParts)
            . $this->summarizeDataParts($dataParts),
        );
    }

    /**
     * @param array<array<string, mixed>> $fileParts
     */
    private function summarizeFileParts(array $fileParts): string
    {
        if ($fileParts === []) {
            return '';
        }

        $summary = "\n\nAttached files:";

        foreach ($fileParts as $filePart) {
            $name = $filePart['name'] ?? 'unnamed';
            $mime = $filePart['mimeType'] ?? 'application/octet-stream';

            if (isset($filePart['url'])) {
                $summary .= sprintf(
                    "\n- %s (%s, URL: %s)",
                    $name,
                    $mime,
                    $filePart['url'],
                );
            } elseif (isset($filePart['raw'])) {
                $summary .= sprintf(
                    "\n- %s (%s, %d bytes; content not extracted)",
                    $name,
                    $mime,
                    strlen($filePart['raw']),
                );
            } else {
                $summary .= sprintf("\n- %s (%s)", $name, $mime);
            }
        }

        return $summary;
    }

    /**
     * @param array<array-key, mixed> $dataParts
     */
    private function summarizeDataParts(array $dataParts): string
    {
        if ($dataParts === []) {
            return '';
        }

        return "\n\nAttached data: " . json_encode(
            $dataParts,
            JSON_THROW_ON_ERROR,
        );
    }

    private function cancel(
        string $taskId,
        ?string $contextId,
        ExecutionEventSink $events,
    ): ExecutionResult {
        $events->onEvent(new ExecutionEvent(
            taskId: $taskId,
            contextId: $contextId,
            type: ExecutionEventType::StateChanged,
            state: TaskState::Canceled,
        ));

        return new ExecutionResult(
            taskId: $taskId,
            contextId: $contextId,
            state: TaskState::Canceled,
        );
    }
}
