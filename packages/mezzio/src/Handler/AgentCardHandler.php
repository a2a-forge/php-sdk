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

        // Spec 8.2: Agent Card discovery precedes protocol interaction, so a
        // client may not yet know which A2A-Version to send. Discovery without
        // a version is therefore served without version negotiation. When a
        // version is explicitly supplied (header or request parameter), it is
        // still negotiated: 1.0 is served, anything else is rejected with
        // VersionNotSupportedError per spec 3.6.2. Actual A2A protocol
        // operations (JsonRpcHandler, RestHandler) keep enforcing negotiation
        // unconditionally and are unaffected by this exemption.
        if ($this->versionIsSupplied($request)) {
            try {
                $this->versions->assertSupported($request);
            } catch (A2aError $e) {
                return $this->errorResponse($e);
            }
        }

        try {
            $card = $this->cardProvider->cardFor($this->agentId);
        } catch (A2aError $e) {
            return $this->errorResponse($e);
        }

        $body = json_encode(
            $card->toArray(),
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        // Spec 8.6.1: Agent Card HTTP endpoints SHOULD include Cache-Control
        // with a max-age directive and an ETag derived from the card content.
        $etag = '"' . hash('sha256', $body) . '"';

        return $this->responses->createResponse(200)
            ->withBody($this->streams->createStream($body))
            ->withHeader('Content-Type', A2aProtocol::MEDIA_TYPE)
            ->withHeader(A2aProtocol::HEADER_VERSION, A2aProtocol::VERSION)
            ->withHeader('Cache-Control', 'max-age=300, public')
            ->withHeader('ETag', $etag);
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
     * Reports whether the client explicitly supplied an A2A-Version, either as
     * a header or as a request parameter (spec 3.6.1 permits both). Absence of
     * both means discovery without a known version, which is served without
     * version negotiation per spec 8.2.
     */
    private function versionIsSupplied(ServerRequestInterface $request): bool
    {
        if ($request->hasHeader(A2aProtocol::HEADER_VERSION)) {
            return true;
        }

        $params = $request->getQueryParams();

        return isset($params[A2aProtocol::HEADER_VERSION])
            || isset($params[strtolower(A2aProtocol::HEADER_VERSION)]);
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
