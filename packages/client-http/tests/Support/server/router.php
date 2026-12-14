<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in web server, used by LocalServerTransportTest.
 * Deterministic loopback endpoints only — no external network.
 */

$path  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$query = [];
parse_str($_SERVER['QUERY_STRING'] ?? '', $query);

switch ($path) {
    case '/echo':
        echo 'echo-ok';
        break;

    case '/slow':
        $ms = min(10000, max(0, (int) ($query['ms'] ?? 0)));
        usleep($ms * 1000);
        echo 'slow-ok';
        break;

    case '/big':
        $bytes = min(1000000, max(0, (int) ($query['bytes'] ?? 0)));
        echo str_repeat('x', $bytes);
        break;

    case '/chunked':
        $bytes = min(1000000, max(0, (int) ($query['bytes'] ?? 0)));
        // No manual Transfer-Encoding header and no Content-Length:
        // flushed output lets the server frame the body itself, so the
        // client receives a streamed (chunked) response.
        header('Content-Type: text/plain');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        $remaining = $bytes;
        while ($remaining > 0) {
            $chunk = min(4096, $remaining);
            echo str_repeat('y', $chunk);
            flush();
            usleep(1000);
            $remaining -= $chunk;
        }

        break;

    case '/sse-ticks':
        // Incremental SSE: frames paced by ?ms= (default 250ms).
        $ms = min(5000, max(0, (int) ($query['ms'] ?? 250)));
        header('Content-Type: text/event-stream');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        for ($i = 1; $i <= 3; $i++) {
            echo "data: {\"tick\":{$i}}\n\n";
            flush();
            usleep($ms * 1000);
        }
        break;

    case '/sse-stall':
        // Headers + one frame, then a stall: idle-timeout bait.
        header('Content-Type: text/event-stream');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        echo "data: {\"tick\":1}\n\n";
        flush();
        usleep(5000000);
        echo "data: {\"tick\":2}\n\n";
        flush();
        break;

    case '/redirect':
        header('Location: /echo', true, 302);
        break;

    case '/redirect-loop':
        header('Location: /redirect-loop', true, 302);
        break;

    case '/headers':
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[$key] = $value;
            }
        }

        header('Content-Type: application/json');
        echo json_encode($headers);
        break;

    case '/status':
        http_response_code(min(599, max(100, (int) ($query['code'] ?? 200))));
        echo 'status-body';
        break;

    default:
        http_response_code(404);
        echo 'not-found';
}
