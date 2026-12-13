<?php

declare(strict_types=1);

namespace A2aForge\Client\Http\Tests\Support;

use RuntimeException;

use function array_merge;
use function ctype_digit;
use function explode;
use function fclose;
use function fopen;
use function fsockopen;
use function getenv;
use function is_array;
use function is_resource;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function shell_exec;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function usleep;

use const PHP_BINARY;

/**
 * Controlled loopback HTTP server (PHP built-in server + router script)
 * for real-transport tests. Started once per test class; readiness is
 * polled on the TCP socket instead of sleeping a fixed interval.
 */
final class LocalServer
{
    /** @var resource|null */
    private $process = null;

    private int $port = 0;

    public function __construct()
    {
        $this->port = self::freePort();
        $router     = __DIR__ . '/server/router.php';
        $logPath    = sys_get_temp_dir() . '/a2a-client-http-server-' . $this->port . '.log';
        $log        = fopen($logPath, 'ab');

        if ($log === false) {
            throw new RuntimeException('Cannot open local test server log.');
        }

        $env                      = getenv();
        $env['PHP_CLI_SERVER_WORKERS'] = '4';

        $this->process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $router],
            [0 => ['pipe', 'r'], 1 => $log, 2 => $log],
            $pipes,
            null,
            is_array($env) ? $env : null,
        );

        if (! is_resource($this->process)) {
            throw new RuntimeException('Cannot start local test server.');
        }

        $this->waitUntilAccepting();
    }

    public function baseUrl(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }

        // The built-in server forks worker processes that can outlive
        // the terminated master and keep the port (and any inherited
        // pipe) open. Kill whatever still listens on our port.
        $pids = shell_exec('lsof -ti tcp:' . $this->port . ' -sTCP:LISTEN 2>/dev/null');

        if (is_string($pids) && trim($pids) !== '') {
            foreach (explode("\n", trim($pids)) as $pid) {
                if (ctype_digit(trim($pid))) {
                    shell_exec('kill -9 ' . trim($pid) . ' 2>/dev/null');
                }
            }
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        assert($socket !== false);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function waitUntilAccepting(): void
    {
        for ($attempt = 0; $attempt < 200; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(25000);
        }

        throw new RuntimeException('Local test server did not start accepting connections.');
    }
}
