<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests\Support;

use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Scripted plain PSR-18 double (no bounded capability): proves the client
 * only claims timeouts when the transport can enforce them.
 */
final class FakePsr18Client implements ClientInterface
{
    /** @var list<ResponseInterface|Throwable> */
    private array $queue;

    /** @var list<RequestInterface> */
    public array $requests = [];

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
        $this->requests[] = $request;
        $next             = array_shift($this->queue);

        if ($next instanceof Throwable) {
            throw $next;
        }

        if ($next === null) {
            throw new RuntimeException('FakePsr18Client queue exhausted.');
        }

        return $next;
    }
}
