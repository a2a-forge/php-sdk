<?php

declare(strict_types=1);

namespace A2aForge\Core;

use RuntimeException;

use function sprintf;

/**
 * A2A protocol error, carrying the JSON-RPC code, the HTTP status and the
 * google.rpc.Status reason required by spec 11.6.
 */
// phpcs:disable WebimpressCodingStandard.NamingConventions.Exception.Suffix
final class A2aError extends RuntimeException
// phpcs:enable WebimpressCodingStandard.NamingConventions.Exception.Suffix
{
    public const ERROR_DOMAIN    = 'a2a-protocol.org';
    public const ERROR_INFO_TYPE = 'type.googleapis.com/google.rpc.ErrorInfo';

    /**
     * @param array<string, string> $metadata google.rpc.ErrorInfo metadata; values must be strings
     */
    private function __construct(
        string $message,
        public readonly int $rpcCode,
        public readonly int $httpStatus,
        public readonly string $status,
        public readonly string $reason,
        public readonly array $metadata = [],
    ) {
        parent::__construct($message);
    }

    public static function taskNotFound(string $taskId): self
    {
        return new self(
            sprintf('The specified task ID does not exist or is not accessible: %s', $taskId),
            -32001,
            404,
            'NOT_FOUND',
            'TASK_NOT_FOUND',
            ['taskId' => $taskId],
        );
    }

    public static function taskNotCancelable(string $taskId): self
    {
        return new self(
            sprintf('Task cannot be canceled: %s', $taskId),
            -32002,
            400,
            'FAILED_PRECONDITION',
            'TASK_NOT_CANCELABLE',
            ['taskId' => $taskId],
        );
    }

    public static function pushNotificationNotSupported(): self
    {
        return new self(
            'Push Notification is not supported by this agent.',
            -32003,
            400,
            'FAILED_PRECONDITION',
            'PUSH_NOTIFICATION_NOT_SUPPORTED',
        );
    }

    public static function unsupportedOperation(string $message): self
    {
        return new self(
            $message,
            -32004,
            405,
            'FAILED_PRECONDITION',
            'UNSUPPORTED_OPERATION',
        );
    }

    public static function contentTypeNotSupported(string $message): self
    {
        return new self(
            $message,
            -32005,
            400,
            'INVALID_ARGUMENT',
            'CONTENT_TYPE_NOT_SUPPORTED',
        );
    }

    public static function invalidAgentResponse(string $message): self
    {
        return new self(
            $message,
            -32006,
            500,
            'INTERNAL',
            'INVALID_AGENT_RESPONSE',
        );
    }

    public static function extendedAgentCardNotConfigured(): self
    {
        return new self(
            'Extended Agent Card is not configured for this agent.',
            -32007,
            404,
            'FAILED_PRECONDITION',
            'EXTENDED_AGENT_CARD_NOT_CONFIGURED',
        );
    }

    public static function agentNotFound(string $agentId): self
    {
        return new self(
            sprintf('The specified agent ID does not exist or is not accessible: %s', $agentId),
            -32008,
            404,
            'NOT_FOUND',
            'AGENT_NOT_FOUND',
            ['agentId' => $agentId],
        );
    }

    public static function versionNotSupported(string $version): self
    {
        return new self(
            sprintf('A2A protocol version "%s" is not supported.', $version),
            -32009,
            400,
            'FAILED_PRECONDITION',
            'VERSION_NOT_SUPPORTED',
        );
    }

    /**
     * Standard JSON-RPC errors (spec 9.5).
     *
     * @param string $message human readable error message
     */
    public static function jsonParse(string $message): self
    {
        return new self($message, -32700, 400, 'INVALID_ARGUMENT', 'JSON_PARSE');
    }

    public static function invalidRequest(string $message): self
    {
        return new self($message, -32600, 400, 'INVALID_ARGUMENT', 'INVALID_REQUEST');
    }

    public static function methodNotFound(string $method): self
    {
        return new self(
            sprintf('Method not found: %s', $method),
            -32601,
            404,
            'NOT_FOUND',
            'METHOD_NOT_FOUND',
            ['method' => $method],
        );
    }

    public static function invalidParams(string $message): self
    {
        return new self($message, -32602, 400, 'INVALID_ARGUMENT', 'INVALID_PARAMS');
    }

    public static function internalError(string $message): self
    {
        return new self($message, -32603, 500, 'INTERNAL', 'INTERNAL');
    }
}
