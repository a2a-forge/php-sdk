<?php

declare(strict_types=1);

namespace A2aForge\Client\Protocol\Tests\Support;

use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use Psr\Http\Message\ResponseInterface;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Builds canned JSON-RPC wire responses in the exact envelope shapes the
 * mezzio server emits (and the bare-task variant spec-shaped peers emit).
 */
final class Responses
{
    /**
     * @param array<string, mixed> $task
     */
    public static function rpcTask(array $task, int $status = 200): ResponseInterface
    {
        return self::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['task' => $task]], $status);
    }

    /**
     * @param array<string, mixed> $task
     */
    public static function rpcBareTask(array $task, int $status = 200): ResponseInterface
    {
        return self::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => $task], $status);
    }

    /**
     * @param array<string, mixed> $errorData google.rpc.Status body
     */
    public static function rpcError(int $code, string $message, array $errorData, int $status = 200): ResponseInterface
    {
        return self::json([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'error'   => ['code' => $code, 'message' => $message, 'data' => $errorData],
        ], $status);
    }

    public static function raw(string $body, int $status = 200): ResponseInterface
    {
        return self::response($body, $status);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data, int $status): ResponseInterface
    {
        return self::response(json_encode($data, JSON_THROW_ON_ERROR), $status);
    }

    private static function response(string $body, int $status): ResponseInterface
    {
        $streams = new StreamFactory();

        return (new ResponseFactory())->createResponse($status)->withBody($streams->createStream($body));
    }
}
