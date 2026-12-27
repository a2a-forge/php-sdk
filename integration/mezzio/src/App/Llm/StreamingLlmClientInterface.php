<?php

declare(strict_types=1);

namespace App\Llm;

use App\Llm\OllamaStreamResponse;
use Generator;

/**
 * Streaming LLM client interface.
 *
 * Implementations yield text chunks as they arrive from the provider's
 * streaming endpoint, enabling incremental delivery to the caller without
 * waiting for the full response.
 */
interface StreamingLlmClientInterface
{
    /**
     * Stream a completion response, yielding text chunks as they arrive.
     *
     * @return Generator<OllamaStreamResponse> Yields successive response chunks.
     */
    public function completeStream(OllamaStreamRequest $request): Generator;

    /**
     * Stream a chat response, yielding text chunks as they arrive.
     *
     * @return Generator<OllamaStreamResponse> Yields successive response chunks.
     */
    public function chatStream(OllamaStreamRequest $request): Generator;
}
