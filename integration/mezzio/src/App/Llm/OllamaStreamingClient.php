<?php

declare(strict_types=1);

namespace App\Llm;

use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

use function array_merge;
use function is_array;
use function json_decode;
use function rtrim;
use function strpos;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Ollama streaming client.
 *
 * Calls `/api/generate?stream=true` and `/api/chat?stream=true`, reading the
 * NDJSON response line by line and yielding text chunks as they arrive.
 *
 * Configuration is read from environment variables:
 *   - OLLAMA_BASE_URL   (default: http://localhost:11434)
 *   - OLLAMA_MODEL      (default: gemma4:e4b-mlx)
 *   - OLLAMA_API_KEY    (optional bearer token)
 */
final class OllamaStreamingClient implements StreamingLlmClientInterface
{
    private Client $http;
    private string $baseUrl;
    private string $defaultModel;
    private ?string $apiKey;

    public function __construct(
        ?string $baseUrl = null,
        ?string $defaultModel = null,
        ?string $apiKey = null,
        ?Client $httpClient = null,
    ) {
        $this->baseUrl      = rtrim($baseUrl ?? $_ENV['OLLAMA_BASE_URL'] ?? 'http://localhost:11434', '/');
        $this->defaultModel = $defaultModel ?? $_ENV['OLLAMA_MODEL'] ?? 'gemma4:e4b-mlx';
        $this->apiKey       = $apiKey ?? $_ENV['OLLAMA_API_KEY'] ?? null;
        $this->http         = $httpClient ?? new Client(['base_uri' => $this->baseUrl, 'timeout' => 1200.0]);
    }

    /**
     * {@inheritDoc}
     *
     * @return Generator<OllamaStreamResponse>
     */
    public function completeStream(OllamaStreamRequest $request): Generator
    {
        $model = $request->model;

        $payload = array_merge([
            'model'  => $model,
            'prompt' => $request->prompt,
            'stream' => true,
        ], $request->options);

        foreach ($this->streamLines('/api/generate', $payload) as $line) {
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                continue;
            }

            $text = (string) ($data['response'] ?? '');

            $done = (bool) ($data['done'] ?? false);

            yield new OllamaStreamResponse(
                text: $text,
                done: $done,
                raw: $data,
            );

            if ($done) {
                return;
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * @return Generator<OllamaStreamResponse>
     */
    public function chatStream(OllamaStreamRequest $request): Generator
    {
        $model = $request->model;

        $payload = array_merge([
            'model'    => $model,
            'messages' => $request->messages,
            'stream'   => true,
        ], $request->options);

        foreach ($this->streamLines('/api/chat', $payload) as $line) {
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                continue;
            }

            /** @var array<array-key, mixed>|null $message */
            $message = $data['message'] ?? null;
            if (! is_array($message)) {
                $message = [];
            }

            $text = (string) ($message['content'] ?? '');

            $done = (bool) ($data['done'] ?? false);

            yield new OllamaStreamResponse(
                text: $text,
                done: $done,
                raw: $data,
            );

            if ($done) {
                return;
            }
        }
    }

    /**
     * Yield each non-empty line from a streaming SSE/NDJSON response.
     *
     * Reads the PSR-7 stream in chunks and buffers partial lines so that
     * callers always receive complete JSON lines.
     *
     * @return Generator<string>
     * @param  array<array-key, mixed> $payload
     */
    private function streamLines(string $path, array $payload): Generator
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->apiKey !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        try {
            $response = $this->http->post(
                $path,
                [
                    'json'    => $payload,
                    'headers' => $headers,
                    'stream'  => true,
                ]
            );
        } catch (GuzzleException $e) {
            throw new RuntimeException('Ollama streaming request failed: ' . $e->getMessage(), 0, $e);
        }

        $stream = $response->getBody();
        $stream->rewind();

        $buffer = '';
        while (! $stream->eof()) {
            $buffer .= $stream->read(8192);

            while (($pos = strpos($buffer, "\n")) !== false) {
                $line   = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                if ($line !== '') {
                    yield $line;
                }
            }
        }

        // Flush any remaining trailing line without a newline.
        $remaining = trim($buffer);
        if ($remaining !== '') {
            yield $remaining;
        }
    }
}
