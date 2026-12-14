<?php

declare(strict_types=1);

/**
 * Fake peer for the negative harness scenarios. Behaviour is selected by
 * the FAKE_PEER_MODE environment variable:
 *
 * - unknown-state: valid card; every JSON-RPC call answers a task in the
 *   invented state TASK_STATE_FUTURE (the F-A9 live scenario)
 * - invalid-card:  discovery answers 200 with malformed JSON
 * - big:           valid card; task payloads carry a ~200KB text part
 *   (the transport size-limit scenario)
 */

$mode = getenv('FAKE_PEER_MODE') ?: 'unknown-state';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

header('Content-Type: application/json');

if ($mode === 'invalid-card' && str_contains((string) $path, 'agent-card')) {
    echo '{this is not json';

    return true;
}

if (str_contains((string) $path, 'agent-card')) {
    $port = $_SERVER['SERVER_PORT'] ?? '0';
    echo json_encode([
        'name' => 'fake-peer',
        'description' => 'Fake harness peer (' . $mode . ')',
        'supportedInterfaces' => [[
            'url' => 'http://127.0.0.1:' . $port . '/a2a',
            'protocolBinding' => 'JSONRPC',
            'protocolVersion' => '1.0',
        ]],
        'version' => '1.0.0',
        'capabilities' => ['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => false],
        'defaultInputModes' => ['text/plain'],
        'defaultOutputModes' => ['text/plain'],
        'skills' => [],
    ]);

    return true;
}

$state = $mode === 'big' ? 'TASK_STATE_COMPLETED' : 'TASK_STATE_FUTURE';
$text  = $mode === 'big' ? str_repeat('x', 200_000) : 'from the future';

echo json_encode([
    'jsonrpc' => '2.0',
    'id' => 1,
    'result' => ['task' => [
        'id' => 'fake-task-1',
        'contextId' => 'ctx-fake',
        'status' => [
            'state' => $state,
            'timestamp' => '2026-12-13T00:00:00.000Z',
            'message' => [
                'messageId' => 'fake-resp-1',
                'contextId' => 'ctx-fake',
                'role' => 'ROLE_AGENT',
                'parts' => [['text' => $text]],
            ],
        ],
    ]],
]);

return true;
