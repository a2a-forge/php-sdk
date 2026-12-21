<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * Protocol constants for the A2A protocol, version 1.0.
 *
 * Verified against https://a2a-protocol.org/latest/specification/ (v1.0.0).
 * Do not change these from memory; re-check the specification.
 */
final class A2aProtocol
{
    /** Major.Minor only. Patch versions MUST NOT be used. */
    public const VERSION = '1.0';

    /** Media type for the HTTP+JSON/REST binding (A2A v1.0.0, spec 11.1). */
    public const MEDIA_TYPE = 'application/json';

    /** The JSON-RPC binding mandates application/json. */
    public const JSONRPC_MEDIA_TYPE = 'application/json';

    /** Well-known URI suffix for agent card discovery (spec 14.3). */
    public const AGENT_CARD_PATH = '/.well-known/agent-card.json';

    /** Public route prefix of this A2A server. */
    public const BASE_PATH = '/a2a';

    // ── Headers (spec 3.6, 14.2) ─────────────────────────────────────

    public const HEADER_VERSION    = 'A2A-Version';
    public const HEADER_EXTENSIONS = 'A2A-Extensions';

    // ── Protocol bindings (spec 4.4.6) ───────────────────────────────

    public const BINDING_JSONRPC   = 'JSONRPC';
    public const BINDING_GRPC      = 'GRPC';
    public const BINDING_HTTP_JSON = 'HTTP+JSON';

    // ── Roles (spec 4.1.5) ──────────────────────────────────────────

    public const ROLE_USER  = 'ROLE_USER';
    public const ROLE_AGENT = 'ROLE_AGENT';

    // ── JSON-RPC method names (spec 9.4) ─────────────────────────────

    public const METHOD_SEND_MESSAGE            = 'SendMessage';
    public const METHOD_SEND_STREAMING_MESSAGE  = 'SendStreamingMessage';
    public const METHOD_GET_TASK                = 'GetTask';
    public const METHOD_LIST_TASKS              = 'ListTasks';
    public const METHOD_CANCEL_TASK             = 'CancelTask';
    public const METHOD_SUBSCRIBE_TO_TASK       = 'SubscribeToTask';
    public const METHOD_GET_EXTENDED_AGENT_CARD = 'GetExtendedAgentCard';

    // ── REST paths (spec 11.3) ───────────────────────────────────────

    public const PATH_MESSAGE_SEND        = '/message:send';
    public const PATH_MESSAGE_STREAM      = '/message:stream';
    public const PATH_TASKS               = '/tasks';
    public const PATH_EXTENDED_AGENT_CARD = '/extendedAgentCard';

    // ── Media types (spec 4.4.1) ─────────────────────────────────────

    public const MODE_TEXT = 'text/plain';
    public const MODE_JSON = 'application/json';

    private function __construct()
    {
    }
}
