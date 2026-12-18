<?php

declare(strict_types=1);

namespace A2aForge\Client\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

use function microtime;

/**
 * A live HTTP response being streamed: status/headers are
 * available immediately, body bytes arrive via {@see chunks()}
 * as the transport delivers them (never pre-buffered).
 *
 * `close()` releases the underlying connection and ends any
 * iteration; abandoning the iterator also closes the body when
 * the generator is collected. Closing a stream is purely
 * client-side unsubscribe — it says nothing about any remote task.
 */
final class StreamedHttpResponse
{
    private bool $closed = false;

    public function __construct(
        private readonly ResponseInterface $response,
        private readonly ?float $deadline = null,
    ) {
    }

    public function statusCode(): int
    {
        return $this->response->getStatusCode();
    }

    public function headerLine(string $name): string
    {
        return $this->response->getHeaderLine($name);
    }

    public function response(): ResponseInterface
    {
        return $this->response;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->response->getBody()->close();
    }

    /**
     * Raw body chunks as they arrive. Throws
     * {@see StreamTransportException} when the overall deadline
     * passes between reads; idle timeouts are enforced by the
     * transport during each blocking read.
     *
     * Reads are deliberately small: PSR-7 bodies over socket
     * transports (Guzzle's StreamHandler) treat `read($n)` as
     * "fill $n or EOF", so a large read would sit on the socket
     * until the buffer fills or the peer closes — silently
     * defeating streaming (verified against Swoole chunked SSE:
     * `read(8192)` burst-delivered every frame at stream end,
     * `read(64)` returned each frame as it arrived). Consumers
     * here are incremental parsers, so 64-byte grains cost
     * nothing observable and a frame completes within the same
     * millisecond its last bytes land.
     *
     * @return iterable<string>
     */
    public function chunks(): iterable
    {
        try {
            $body = $this->response->getBody();

            while (! $this->closed && ! $body->eof()) {
                if ($this->deadline !== null && microtime(true) > $this->deadline) {
                    throw new StreamTransportException(
                        'Streaming response exceeded its overall time budget.',
                        StreamTransportException::CATEGORY_OVERALL_DEADLINE,
                    );
                }

                try {
                    $chunk = $body->read(64);
                } catch (\Throwable $e) {
                    throw new StreamTransportException(
                        'Streaming read failed: ' . $e->getMessage(),
                        StreamTransportException::CATEGORY_IDLE_READ,
                        $e,
                    );
                }
                if ($chunk === '') {
                    if ($body->eof()) {
                        break;
                    }
                    continue;
                }

                yield $chunk;
            }
        } finally {
            $this->close();
        }
    }
}
