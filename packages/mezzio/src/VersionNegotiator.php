<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\A2aProtocol;
use A2aForge\Core\A2aError;
use Psr\Http\Message\ServerRequestInterface;

use function explode;
use function is_string;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * Negotiates the A2A protocol version (spec 3.6).
 *
 * The version may arrive as the `A2A-Version` header or, per spec 3.6, as a
 * request parameter. An absent or empty value means 0.3 and is rejected
 * because this server implements 1.0 only. Patch versions are not considered
 * during negotiation.
 */
final readonly class VersionNegotiator
{
    /**
     * @throws A2aError
     */
    public function assertSupported(ServerRequestInterface $request): void
    {
        $version = $this->resolve($request);

        if ($version === '1.0') {
            return;
        }

        throw A2aError::versionNotSupported($version);
    }

    private function resolve(ServerRequestInterface $request): string
    {
        $header = trim($request->getHeaderLine(A2aProtocol::HEADER_VERSION));

        if ($header !== '') {
            return $this->majorMinor($header);
        }

        $params = $request->getQueryParams();

        /** @var mixed $param */
        $param = $params[A2aProtocol::HEADER_VERSION] ?? $params[strtolower(A2aProtocol::HEADER_VERSION)] ?? null;

        if (is_string($param) && trim($param) !== '') {
            return $this->majorMinor(trim($param));
        }

        return '0.3';
    }

    /**
     * Reduce "1.0.3" to "1.0": patch versions are not negotiated.
     */
    private function majorMinor(string $value): string
    {
        $value = trim($value);

        if (! str_starts_with($value, '1.')) {
            return $value;
        }

        $parts = explode('.', $value);

        return $parts[0] . '.' . ($parts[1] ?? '0');
    }
}
