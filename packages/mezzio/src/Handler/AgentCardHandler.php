<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Handler;

use A2aForge\Core\A2aError;
use A2aForge\Core\A2aProtocol;
use A2aForge\Core\AgentCardProviderInterface;
use A2aForge\Mezzio\VersionNegotiator;
use A2aForge\Mezzio\ErrorResponseFactory;
use Override;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function json_encode;
use function strtolower;

use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Serves the public A2A Agent Card (spec 8.2, well-known URI in spec 14.3).
 *
 * Depends only on the native {@see AgentCardProviderInterface} port
 * (E5 WS2): agent lookup and card construction are host responsibilities
 * behind that contract; unknown agents surface as the protocol
 * {@see A2aError::agentNotFound()} response.
 */
final readonly class AgentCardHandler implements RequestHandlerInterface
{
    public function __construct(
        private AgentCardProviderInterface $cardProvider,
        private VersionNegotiator $versions,
        private ErrorResponseFactory $errors,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private string $agentId,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (strtolower($request->getMethod()) !== 'get') {
            return $this->error(405, 'Method not allowed.');
        }

        try {
            $this->versions->assertSupported($request);
        } catch (A2aError $e) {
            return $this->errorResponse($e);
        }

        try {
            $card = $this->cardProvider->cardFor($this->agentId);
        } catch (A2aError $e) {
            return $this->errorResponse($e);
        }

        return $this->jsonResponse($card->toArray())
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION);
    }

    private function error(int $status, string $message): ResponseInterface
    {
        return $this->jsonResponse(['error' => $message], $status)
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE);
    }

    private function errorResponse(A2aError $error): ResponseInterface
    {
        return $this->jsonResponse($this->errors->toStatusBody($error), $error->httpStatus)
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE);
    }

    /**
     * PSR-17 JSON response (E2 §7) with Diactoros JsonResponse-compatible
     * encoding flags so wire bytes are unchanged.
     *
     * @param array<string, mixed> $data
     */
    private function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        $body = json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return $this->responses->createResponse($status)
            ->withBody($this->streams->createStream($body));
    }
}
