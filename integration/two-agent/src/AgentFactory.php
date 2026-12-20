<?php

declare(strict_types=1);

namespace A2aForge\Harness;

use A2aForge\Client\Http\BoundedHttpClientInterface;
use A2aForge\Client\Http\GuzzleBoundedHttpClient;
use A2aForge\Client\Protocol\ClientConfig;
use A2aForge\Core\AgentCardData;
use A2aForge\Core\AgentExecutorInterface;
use A2aForge\Core\SkillData;
use A2aForge\Mezzio\ServerConfig;
use A2aForge\Storage\Sqlite\SqliteTaskStore;
use GuzzleHttp\Client as GuzzleClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use RuntimeException;

/**
 * Shared harness composition: both the HTTP server processes and the
 * worker processes build their executor/card/config from the same
 * environment contract, but each process owns its own instances and its
 * own SQLite database file. Nothing is shared between the two agents.
 *
 * Environment:
 * - A2A_HARNESS_AGENT                  researcher|coordinator
 * - A2A_HARNESS_DB                     SQLite file path (per agent)
 * - A2A_HARNESS_DISCOVERY_PATH         own discovery path (default well-known)
 * - A2A_HARNESS_RESEARCHER_ENDPOINT    coordinator only: researcher RPC endpoint
 * - A2A_HARNESS_RESEARCHER_DISCOVERY   coordinator only: researcher discovery path
 */
final class AgentFactory
{
    public const AGENT_RESEARCHER  = 'researcher';
    public const AGENT_COORDINATOR = 'coordinator';

    public static function executor(string $agent): AgentExecutorInterface
    {
        if ($agent === self::AGENT_RESEARCHER) {
            return new ResearcherExecutor();
        }

        $config = ClientConfig::fromArray([
            'endpoint' => self::env('A2A_HARNESS_RESEARCHER_ENDPOINT'),
            'discovery_path' => self::env('A2A_HARNESS_RESEARCHER_DISCOVERY', '/.well-known/agent-card.json'),
            'transport_timeout_seconds' => 10,
            'poll_interval_ms' => 100,
        ]);

        $bounded = GuzzleBoundedHttpClient::wrap(new GuzzleClient());

        if (! $bounded instanceof BoundedHttpClientInterface) {
            throw new RuntimeException('Harness requires a bounded Guzzle transport.');
        }

        return new CoordinatorExecutor($config, $bounded, new RequestFactory(), new StreamFactory());
    }

    public static function card(string $agent, string $advertisedEndpoint, ?string $jsonRpcEndpoint = null): AgentCardData
    {
        $isResearcher = $agent === self::AGENT_RESEARCHER;

        return new AgentCardData(
            name: $agent,
            description: $isResearcher ? 'Deterministic harness researcher' : 'Harness coordinator delegating to the researcher',
            version: '1.0.0',
            supportedInterfaces: [
                ['url' => $jsonRpcEndpoint ?? $advertisedEndpoint, 'protocolBinding' => 'JSONRPC', 'protocolVersion' => '1.0'],
                ['url' => $advertisedEndpoint, 'protocolBinding' => 'HTTP+JSON', 'protocolVersion' => '1.0'],
            ],
            capabilities: ['streaming' => true, 'pushNotifications' => false, 'extendedAgentCard' => false],
            skills: [new SkillData(
                id: $isResearcher ? 'research' : 'delegate',
                name: $isResearcher ? 'Research' : 'Delegate',
                description: $isResearcher ? 'Answers research questions deterministically' : 'Delegates research to the researcher agent',
                examples: [$isResearcher ? 'research fragmentation' : 'delegate: research fragmentation'],
                tags: ['harness'],
            )],
        );
    }

    public static function serverConfig(string $agent, string $baseUrl): ServerConfig
    {
        return ServerConfig::fromArray([
            'agent_id' => $agent,
            'base_url' => $baseUrl,
            'base_path' => '/a2a',
            'discovery_path' => self::env('A2A_HARNESS_DISCOVERY_PATH', '/.well-known/agent-card.json'),
            'execution_timeout_seconds' => 30,
            'lease_seconds' => 10,
            'worker_lease_seconds' => 40,
            'worker_idle_sleep_ms' => 100,
            'stream_max_lifetime_seconds' => 10,
        ]);
    }

    public static function store(): SqliteTaskStore
    {
        return new SqliteTaskStore(self::env('A2A_HARNESS_DB'));
    }

    public static function env(string $name, ?string $default = null): string
    {
        $value = getenv($name);

        if ($value === false || $value === '') {
            if ($default !== null) {
                return $default;
            }

            throw new RuntimeException('Missing required harness environment variable ' . $name . '.');
        }

        return $value;
    }
}
