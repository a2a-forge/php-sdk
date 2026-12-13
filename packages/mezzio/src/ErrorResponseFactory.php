<?php

declare(strict_types=1);

namespace A2aForge\Mezzio;

use A2aForge\Core\A2aError;

/**
 * Serializes errors into the two shapes the specification requires.
 *
 * REST (spec 11.6): google.rpc.Status representation.
 * JSON-RPC (spec 9.5): JSON-RPC 2.0 error object.
 */
final class ErrorResponseFactory
{
    /**
     * google.rpc.Status body, per spec 11.6.
     *
     * @return array<string, mixed>
     */
    public function toStatusBody(A2aError $error): array
    {
        $details = [
            [
                '@type'  => A2aError::ERROR_INFO_TYPE,
                'reason' => $error->reason,
                'domain' => A2aError::ERROR_DOMAIN,
            ],
        ];

        if ($error->metadata !== []) {
            $details[0]['metadata'] = $error->metadata;
        }

        return [
            'error' => [
                'code'    => $error->httpStatus,
                'status'  => $error->status,
                'message' => $error->getMessage(),
                'details' => $details,
            ],
        ];
    }

    /**
     * JSON-RPC 2.0 error response, per spec 9.5.
     *
     * @return array<string, mixed>
     */
    public function toJsonRpcError(A2aError $error, string|int|null $id): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => [
                'code'    => $error->rpcCode,
                'message' => $error->getMessage(),
                'data'    => $this->toStatusBody($error)['error'],
            ],
        ];
    }
}
