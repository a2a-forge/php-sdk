<?php

declare(strict_types=1);

namespace A2aForge\Mezzio\Tests\Support;

use A2aForge\Core\A2aProtocol;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use Psr\Http\Message\ResponseInterface;

use function explode;
use function json_decode;
use function json_encode;
use function str_starts_with;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Request/response fixtures for protocol handler tests, built only
 * on Diactoros request types and CORE constants.
 */
final class Requests
{
    public static function jsonRpc(
        string $body,
        string $version = A2aProtocol::VERSION,
        string $path = '/a2a',
    ): ServerRequest {
        return self::request('POST', $path, $body, 'application/json', $version);
    }

    public static function rest(
        string $method,
        string $path,
        string $body = '',
        string $version = A2aProtocol::VERSION,
    ): ServerRequest {
        return self::request($method, $path, $body, A2aProtocol::MEDIA_TYPE, $version);
    }

    private static function request(
        string $method,
        string $path,
        string $body,
        string $contentType,
        string $version,
    ): ServerRequest {
        $request = new ServerRequest(
            [],
            [],
            new Uri('http://localhost:8080' . $path),
            $method,
            'php://temp',
        );

        $request->getBody()->write($body);
        $request->getBody()->rewind();

        return $request
            ->withHeader('Content-Type', $contentType)
            ->withHeader(A2aProtocol::HEADER_VERSION, $version);
    }

    /**
     * @return array<string, mixed>
     */
    public static function body(ResponseInterface $response): array
    {
        return (array) json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed>|list<mixed> $data
     */
    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_THROW_ON_ERROR);
    }

    /**
     * Split an SSE body into decoded frames.
     *
     * @return list<array<string, mixed>>
     */
    public static function sseFrames(ResponseInterface $response): array
    {
        $frames = [];

        foreach (explode("\n\n", trim((string) $response->getBody())) as $chunk) {
            if (! str_starts_with($chunk, 'data: ')) {
                continue;
            }

            $frames[] = (array) json_decode(substr($chunk, 6), true, 512, JSON_THROW_ON_ERROR);
        }

        return $frames;
    }
}
