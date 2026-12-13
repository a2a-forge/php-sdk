<?php

declare(strict_types=1);

namespace A2aForge\Core\Tests;

use A2aForge\Core\A2aError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class A2aErrorTest extends TestCase
{
    /**
     * @return iterable<string, array{A2aError, int, int, string}>
     */
    public static function errorProvider(): iterable
    {
        yield 'task not found' => [A2aError::taskNotFound('t1'), -32001, 404, 'TASK_NOT_FOUND'];
        yield 'not cancelable' => [A2aError::taskNotCancelable('t1'), -32002, 400, 'TASK_NOT_CANCELABLE'];
        yield 'push unsupported' => [
            A2aError::pushNotificationNotSupported(),
            -32003,
            400,
            'PUSH_NOTIFICATION_NOT_SUPPORTED',
        ];
        yield 'unsupported op' => [A2aError::unsupportedOperation('x'), -32004, 405, 'UNSUPPORTED_OPERATION'];
        yield 'content type' => [A2aError::contentTypeNotSupported('x'), -32005, 400, 'CONTENT_TYPE_NOT_SUPPORTED'];
        yield 'invalid response' => [A2aError::invalidAgentResponse('x'), -32006, 500, 'INVALID_AGENT_RESPONSE'];
        yield 'extended card' => [
            A2aError::extendedAgentCardNotConfigured(),
            -32007,
            404,
            'EXTENDED_AGENT_CARD_NOT_CONFIGURED',
        ];
        yield 'version' => [A2aError::versionNotSupported('0.3'), -32009, 400, 'VERSION_NOT_SUPPORTED'];
        yield 'json parse' => [A2aError::jsonParse('x'), -32700, 400, 'JSON_PARSE'];
        yield 'invalid request' => [A2aError::invalidRequest('x'), -32600, 400, 'INVALID_REQUEST'];
        yield 'method not found' => [A2aError::methodNotFound('X'), -32601, 404, 'METHOD_NOT_FOUND'];
        yield 'invalid params' => [A2aError::invalidParams('x'), -32602, 400, 'INVALID_PARAMS'];
        yield 'internal' => [A2aError::internalError('x'), -32603, 500, 'INTERNAL'];
    }

    #[Test]
    #[DataProvider('errorProvider')]
    public function carriesSpecificationCodes(A2aError $error, int $rpc, int $http, string $reason): void
    {
        self::assertSame($rpc, $error->rpcCode);
        self::assertSame($http, $error->httpStatus);
        self::assertSame($reason, $error->reason);
        self::assertNotSame('', $error->getMessage());
    }

    #[Test]
    public function taskNotFoundIncludesTaskIdInMetadata(): void
    {
        $error = A2aError::taskNotFound('abc');

        self::assertSame(['taskId' => 'abc'], $error->metadata);
        self::assertStringContainsString('abc', $error->getMessage());
    }

    #[Test]
    public function isARuntimeException(): void
    {
        self::assertInstanceOf(RuntimeException::class, A2aError::internalError('x'));
    }
}
