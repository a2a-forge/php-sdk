<?php

declare(strict_types=1);

namespace A2aForge\Harness\Tests\Support;

use RuntimeException;

use function array_merge;
use function fclose;
use function file_get_contents;
use function getenv;
use function microtime;
use function mkdir;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function stream_context_create;
use function stream_socket_server;
use function stream_socket_get_name;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function usleep;

use const PHP_BINARY;

/**
 * Owns the harness child processes (agent HTTP servers + workers + fake
 * peers). Every process gets its own log file in a per-run temp directory
 * and is always terminated in {@see stopAll()}; ports are picked from the
 * free-port pool at spawn time. No process outlives the test class.
 */
final class Processes
{
    /** @var list<resource> */
    private array $owned = [];

    private readonly string $dir;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/a2a-two-agent-' . uniqid('', true);

        mkdir($this->dir, 0777, true);
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            throw new RuntimeException('Unable to allocate a free port.');
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * Starts one agent HTTP server (PHP built-in server + router script).
     *
     * @param array<string, string> $extraEnv
     *
     * @return array{port: int, url: string, db: string}
     */
    public function startAgent(string $agent, ?int $port = null, ?string $db = null, array $extraEnv = []): array
    {
        $port ??= self::freePort();
        $db   ??= $this->dir . '/' . $agent . '-' . $port . '.sqlite';

        $env = array_merge(getenv(), [
            'A2A_HARNESS_AGENT' => $agent,
            'A2A_HARNESS_DB' => $db,
            // Deliberately no PHP_CLI_SERVER_WORKERS: forked server workers
            // would survive proc_terminate as orphans. One process per
            // server keeps teardown exact; workers are separate processes.
        ], $extraEnv);

        $router = dirname(__DIR__, 2) . '/server/router.php';

        $this->spawn([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], $env, $agent . '-server-' . $port);

        return [
            'port' => $port,
            'url' => 'http://127.0.0.1:' . $port,
            'db' => $db,
        ];
    }

    /**
     * Starts the CORE TaskWorker process for an already-running agent.
     *
     * @param array<string, string> $extraEnv
     */
    public function startWorker(string $agent, string $db, array $extraEnv = []): void
    {
        $env = array_merge(getenv(), [
            'A2A_HARNESS_AGENT' => $agent,
            'A2A_HARNESS_DB' => $db,
        ], $extraEnv);

        $worker = dirname(__DIR__, 2) . '/worker.php';

        $this->spawn([PHP_BINARY, $worker], $env, $agent . '-worker-' . uniqid());
    }

    /**
     * Starts the scripted fake peer (unknown-state / invalid-card / big).
     *
     * @return array{port: int, url: string}
     */
    public function startFakePeer(string $mode): array
    {
        $port = self::freePort();
        $peer = dirname(__DIR__, 2) . '/server/fake-peer.php';

        $this->spawn(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $peer],
            array_merge(getenv(), ['FAKE_PEER_MODE' => $mode]),
            'fake-peer-' . $mode . '-' . $port,
        );

        $this->waitForHttp('http://127.0.0.1:' . $port . '/.well-known/agent-card.json');

        return ['port' => $port, 'url' => 'http://127.0.0.1:' . $port];
    }

    /**
     * Polls a URL until it answers (any HTTP status) or the deadline hits.
     */
    public function waitForHttp(string $url, float $timeoutSeconds = 15.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $context  = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);

        while (microtime(true) < $deadline) {
            $body = @file_get_contents($url, false, $context);

            if ($body !== false) {
                return;
            }

            usleep(100_000);
        }

        throw new RuntimeException('Server at ' . $url . ' did not become ready. Logs: ' . $this->dir);
    }

    public function stopAll(): void
    {
        foreach ($this->owned as $process) {
            // Kill any children first (defense in depth: the built-in
            // server must stay single-process, but a stray fork must never
            // outlive the suite).
            $pid = proc_get_status($process)['pid'];

            if ($pid > 0) {
                @shell_exec('pkill -P ' . $pid . ' 2>/dev/null');
            }

            proc_terminate($process);
        }

        foreach ($this->owned as $process) {
            $deadline = microtime(true) + 3.0;

            while (microtime(true) < $deadline) {
                if (! proc_get_status($process)['running']) {
                    break;
                }

                usleep(50_000);
            }

            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }

            proc_close($process);
        }

        $this->owned = [];
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $env
     */
    private function spawn(array $command, array $env, string $label): void
    {
        $log = $this->dir . '/' . $label . '.log';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $log, 'w'],
            2 => ['file', $log, 'a'],
        ];

        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__, 2), $env);

        if (! is_resource($process)) {
            throw new RuntimeException('Failed to spawn ' . $label . '; see logs in ' . $this->dir);
        }

        fclose($pipes[0]);
        $this->owned[] = $process;
    }
}
