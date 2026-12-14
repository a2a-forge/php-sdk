<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests\Support;

use A2aForge\Client\Http\StreamedHttpResponse;
use A2aForge\Client\Http\StreamingHttpTransportInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;

use function array_shift;
use function array_values;

/**
 * Queued streaming-transport double: each send pops the next
 * queued response (or throws the queued PSR-18 failure) and
 * records the request plus the timeout arguments it was called
 * with, so tests can assert the client's timeout wiring.
 */
final class FakeStreamingTransport implements StreamingHttpTransportInterface
{
    /** @var list<StreamedHttpResponse|ClientExceptionInterface> */
    private array $queue;

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<array{idle: float, overall: ?float}> */
    public array $timeouts = [];

    /** @var list<StreamedHttpResponse> */
    public array $issued = [];

    /**
     * @param list<StreamedHttpResponse|ClientExceptionInterface> $queue
     */
    public function __construct(array $queue)
    {
        $this->queue = array_values($queue);
    }

    public function sendStream(
        RequestInterface $request,
        float $idleTimeoutSeconds,
        ?float $overallTimeoutSeconds = null,
    ): StreamedHttpResponse {
        $this->requests[] = $request;
        $this->timeouts[] = ['idle' => $idleTimeoutSeconds, 'overall' => $overallTimeoutSeconds];

        $next = array_shift($this->queue);

        if ($next === null) {
            throw new FakeTransportException('FakeStreamingTransport queue exhausted.');
        }

        if ($next instanceof ClientExceptionInterface) {
            throw $next;
        }

        $this->issued[] = $next;

        return $next;
    }
}
