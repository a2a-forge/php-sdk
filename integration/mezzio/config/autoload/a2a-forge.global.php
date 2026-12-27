<?php

declare(strict_types=1);

use A2aForge\Core\A2aProtocol;

return [
    'a2a-forge' => [
        'agent_id' => 'demo-agent',
        'base_url' => getenv('A2A_BASE_URL') ?: 'http://127.0.0.1:8098',
        'base_path' => getenv('A2A_BASE_PATH') ?: '/a2a',
        'discovery_path' => '/.well-known/agent-card.json',
        'stream_poll_interval_ms' => 100,
        'llm_model' => 'gemma4:e4b-mlx',
        'card' => [
            "name" => 'A2A Forge Mezzio Demo',
            "description" => 'A small PHP agent demonstrating A2A Forge with Mezzio, PostgreSQL/SQLite persistence and server-sent event streaming.',
            "version" => '1.0.0',
            "supportedInterfaces" => [
                [
                    'url' => (getenv('A2A_BASE_URL') ?: 'http://127.0.0.1:8098') 
                        . (getenv('A2A_BASE_PATH') ?: '/a2a'),
                    'protocolBinding' => A2aProtocol::BINDING_JSONRPC,
                    'protocolVersion' => A2aProtocol::VERSION,
                ],
                [
                    'url' => (getenv('A2A_BASE_URL') ?: 'http://127.0.0.1:8098') 
                        . (getenv('A2A_BASE_PATH') ?: '/a2a'),
                    'protocolBinding' => A2aProtocol::BINDING_HTTP_JSON,
                    'protocolVersion' => A2aProtocol::VERSION,
                ],
            ],
            "capabilities" => [
                'streaming'         => true,
                'pushNotifications' => false,
                'extendedAgentCard' => false,
            ],
        ],
        'storage' => [
            'backend' => getenv('A2A_STORAGE_BACKEND') ?: 'sqlite',
            'sqlite' => [
                'database_path' => getenv('A2A_SQLITE_DATABASE_PATH')
                    ?: dirname(__DIR__, 2) . '/data/a2a-tasks.db',
            ],
            'postgresql' => [
                'host'     => getenv('A2A_PG_HOST') ?: 'localhost',
                'port'     => getenv('A2A_PG_PORT') ?: '5432',
                'dbname'   => getenv('A2A_PG_DBNAME') ?: 'a2a_forge',
                'user'     => getenv('A2A_PG_USER') ?: null,
                'password' => getenv('A2A_PG_PASSWORD') ?: null,
                'sslmode'  => getenv('A2A_PG_SSLMODE') ?: 'prefer',
            ],
        ],
        'worker' => [
            'id' => 'demo-worker',
            'verbose' => true,
            'resumable' => false,
        ],
    ],
];
