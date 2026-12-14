<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests\Support;

use A2aForge\Client\Http\BoundedHttpClientInterface;
use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Scripted bounded transport: returns queued responses or throws queued
 * throwables, recording every request and every timeout it was given.
 */
final class FakeBoundedClient implements BoundedHttpClientInterface
{
    /** @var list<ResponseInterface|Throwable> */
    private array $queue;

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<float> */
    public array $timeouts = [];

    /**
     * @param list<ResponseInterface|Throwable> $queue
     */
    public function __construct(array $queue)
    {
        $this->queue = $queue;
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->sendBounded($request, 0.0);
    }

    #[Override]
    public function sendBounded(RequestInterface $request, float $timeoutSeconds): ResponseInterface
    {
        $this->requests[]  = $request;
        $this->timeouts[]  = $timeoutSeconds;
        $next              = array_shift($this->queue);

        if ($next instanceof Throwable) {
            throw $next;
        }

        if ($next === null) {
            throw new RuntimeException('FakeBoundedClient queue exhausted.');
        }

        return $next;
    }
}
