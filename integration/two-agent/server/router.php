<?php

declare(strict_types=1);

/**
 * Built-in-server router for one harness agent process.
 *
 * Dispatch follows A2aRouteRegistrar::definitions(): the discovery path
 * serves the Agent Card, POST / and POST {basePath} serve JSON-RPC (the
 * TCK's JsonRpcClient posts to "/" relative to the advertised base URL),
 * and everything under {basePath}/ serves the REST binding. Each request composes a
 * fresh AgentServer (stateless handlers over the agent's own SQLite
 * store), exactly like production composition per process.
 */

use A2aForge\Harness\AgentFactory;
use A2aForge\Mezzio\AgentServer;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\Diactoros\StreamFactory;

require __DIR__ . '/../vendor/autoload.php';

// Prevent script termination when a streaming client disconnects early.
// SSE streams are long-lived; clients may abort before the task completes.
ignore_user_abort(true);

$agent   = AgentFactory::env('A2A_HARNESS_AGENT');
$baseUrl = 'http://127.0.0.1:' . ($_SERVER['SERVER_PORT'] ?? '0000');

$config = AgentFactory::serverConfig($agent, $baseUrl);
$jsonRpcEndpoint = rtrim($config->baseUrl, '/');
$restEndpoint    = $config->advertisedEndpoint();

$server = AgentServer::create(
    $config,
    AgentFactory::executor($agent),
    new \A2aForge\Core\StaticAgentCardProvider(
        AgentFactory::card($agent, $restEndpoint, $jsonRpcEndpoint),
        $agent,
    ),
    AgentFactory::store(),
    new ResponseFactory(),
    new StreamFactory(),
);

$request = ServerRequestFactory::fromGlobals();

$path   = $request->getUri()->getPath();
$method = strtoupper($request->getMethod());
$base   = $config->basePath === '' ? '' : $config->basePath;

$response = match (true) {
    $method === 'GET' && $path === $config->discoveryPath => $server->agentCardHandler()->handle($request),
    $method === 'POST' && ($path === '/' || $path === $base) => $server->jsonRpcHandler()->handle($request),
    $base !== '' && str_starts_with($path, $base . '/') => $server->restHandler()->handle($request),
    default => null,
};

if ($response === null) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"not found"}';

    return true;
}

http_response_code($response->getStatusCode());

foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $value) {
        header($name . ': ' . $value, false);
    }
}

try {
    $body = $response->getBody();
    if ($body->isSeekable()) {
        $body->rewind();
    }
    while (!$body->eof()) {
        echo $body->read(8192);
        @flush();
    }
} catch (\Throwable $e) {
    // Client disconnected during streaming: end gracefully without
    // killing the single-process built-in server.
}

return true;
