<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\ExecutionRequest;
use Psr\Http\Message\RequestInterface;

use function is_array;
use function json_encode;
use function rawurlencode;
use function rtrim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Streaming REST (HTTP+JSON) client: `POST {endpoint}/message:stream`
 * and `POST {endpoint}/tasks/{id}:subscribe` per
 * {@see A2aProtocol}; each SSE `data:` payload is a bare
 * StreamResponse.
 *
 * The configured endpoint is the binding base (scheme, authority
 * and mount path, e.g. `http://host:8080/a2a`) — the same value
 * the JSON-RPC clients use — and the REST paths are appended.
 */
final class RestStreamingA2aClient extends AbstractStreamingA2aClient
{
    protected function buildStreamRequest(ExecutionRequest $request): RequestInterface
    {
        $body = ['message' => $this->wireMessage($request)];

        $configuration = $this->wireConfiguration($request);
        if ($configuration !== null) {
            $body['configuration'] = $configuration;
        }

        return $this->requests
            ->createRequest('POST', $this->base() . A2aProtocol::PATH_MESSAGE_STREAM)
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE)
            ->withHeader('Accept', 'text/event-stream')
            ->withHeader(A2aProtocol::HEADER_VERSION, $this->config->protocolVersion)
            ->withBody($this->streams->createStream(
                json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ));
    }

    protected function buildSubscribeRequest(string $taskId): RequestInterface
    {
        return $this->requests
            ->createRequest('POST', $this->base() . A2aProtocol::PATH_TASKS . '/' . rawurlencode($taskId) . ':subscribe')
            ->withHeader('Accept', 'text/event-stream')
            ->withHeader(A2aProtocol::HEADER_VERSION, $this->config->protocolVersion);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    protected function unwrapFrame(array $payload): array
    {
        if (isset($payload['error']) && is_array($payload['error'])) {
            /** @var array<string, mixed> $error */
            $error = $payload['error'];

            throw new RemoteStreamErrorException($error);
        }

        return $payload;
    }

    private function base(): string
    {
        return rtrim($this->config->endpoint, '/');
    }
}
