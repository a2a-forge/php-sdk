<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\ExecutionRequest;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;

use function array_key_exists;
use function is_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Streaming JSON-RPC client: {@see A2aProtocol::METHOD_SEND_STREAMING_MESSAGE}
 * and {@see A2aProtocol::METHOD_SUBSCRIBE_TO_TASK} over the
 * streaming transport. Each SSE `data:` payload is one JSON-RPC
 * response whose `result` is a single StreamResponse — the shape
 * {@see \A2aForge\Mezzio\Handler\JsonRpcHandler} produces.
 *
 * Separate class by design: the blocking
 * {@see JsonRpcA2aClient} is untouched, and streaming requires a
 * transport that truly streams
 * ({@see \A2aForge\Client\Http\StreamingHttpTransportInterface},
 * e.g. `GuzzleStreamingHttpTransport::wrap()`); construction with
 * a plain PSR-18 client is impossible by type.
 */
final class StreamingJsonRpcA2aClient extends AbstractStreamingA2aClient
{
    private int $nextRequestId = 1;

    protected function buildStreamRequest(ExecutionRequest $request): RequestInterface
    {
        $params = ['message' => $this->wireMessage($request)];

        $configuration = $this->wireConfiguration($request);
        if ($configuration !== null) {
            $params['configuration'] = $configuration;
        }

        return $this->rpcRequest(A2aProtocol::METHOD_SEND_STREAMING_MESSAGE, $params);
    }

    protected function buildSubscribeRequest(string $taskId): RequestInterface
    {
        return $this->rpcRequest(A2aProtocol::METHOD_SUBSCRIBE_TO_TASK, ['id' => $taskId]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function rpcRequest(string $method, array $params): RequestInterface
    {
        $envelope = [
            'jsonrpc' => '2.0',
            'id'      => $this->nextRequestId++,
            'method'  => $method,
            'params'  => $params,
        ];

        return $this->requests
            ->createRequest('POST', $this->config->endpoint)
            ->withHeader('Content-Type', A2aProtocol::JSONRPC_MEDIA_TYPE)
            ->withHeader('Accept', 'text/event-stream')
            ->withHeader(A2aProtocol::HEADER_VERSION, $this->config->protocolVersion)
            ->withBody($this->streams->createStream(
                json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ));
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

        $result = $payload['result'] ?? null;

        if (is_array($result)) {
            /** @var array<array-key, mixed> $result */
            return $result;
        }

        // Tolerate spec-shaped peers that stream a bare
        // StreamResponse without the JSON-RPC envelope.
        if (
            array_key_exists('task', $payload)
            || array_key_exists('statusUpdate', $payload)
            || array_key_exists('artifactUpdate', $payload)
            || array_key_exists('message', $payload)
        ) {
            return $payload;
        }

        throw new InvalidArgumentException('JSON-RPC stream frame without a result payload.');
    }
}
