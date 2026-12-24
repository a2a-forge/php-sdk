# Phase 47 — Evidence

## Repository State

- **Branch**: main
- **HEAD**: `4498028c6f05bb2d45907422f6759364eb11ff17`
- **Working tree**: Clean
- **Tag**: v1.0.1-1-g4498028

## License

- Current: MIT License (Copyright 2026 A2A Forge contributors)
- Required for community listing: Apache-2.0
- Source: https://a2a-protocol.org/latest/community

## Security Scheme Implementation

- File: `packages/core/src/AgentCardData.php`
- `securitySchemes`: `array<string, mixed>` (pass-through)
- `securityRequirements`: `list<array<string, mixed>>` (pass-through)
- Emitted in `toArray()` only when non-empty
- No validation, no enforcement, no WWW-Authenticate handling

## Client Authentication

- `packages/client/src/JsonRpcA2aClient.php`: Sets Content-Type, Accept, A2A-Version headers. No Authorization header.
- `packages/client-http/src/GuzzleBoundedHttpClient.php`: No credential injection.
- `ResponseSizeExceededException`: Excludes URLs, headers, body from error messages (credential-safe).

## Mezzio Handlers

- `packages/mezzio/src/Handler/JsonRpcHandler.php`: Standard PSR-15 handler. No auth logic.
- `packages/mezzio/src/Handler/RestHandler.php`: Standard PSR-15 handler. No auth logic.
- `packages/mezzio/src/ErrorResponseFactory.php`: Protocol error responses only. No 401/403 handling.

## CI Workflow

- File: `.github/workflows/ci.yml`
- PHP versions: 8.3, 8.4
- Tests: PHPUnit for all 5 packages + two-agent integration
- Static analysis: Psalm, PHPCS
- Docs: Zensical build validation

## Package Dependencies (verified from composer.json)

| Package | Runtime Dependencies |
|---|---|
| core | php >=8.3 |
| client-http | core, guzzlehttp/guzzle ^7.10, PSR-18, PSR-7, PSR-17 |
| client | core, client-http, PSR-18, PSR-17, PSR-7 |
| storage-sqlite | core, ext-pdo, ext-pdo_sqlite |
| mezzio | core, mezzio/mezzio ^3.23, laminas/laminas-diactoros ^3.8, PSR-15, PSR-7, PSR-17, PSR-11 |

## TCK Evidence

- Phase 26 MUST matrix: `audit/a2a-v1/tck/AUDIT-TCK-MUST-MATRIX.md`
- Phase 26 results: `audit/a2a-v1/tck/AUDIT-TCK-RESULTS.md`
- TCK source: `a2aproject/a2a-tck`, commit `5e6f37c`
- Evidence files: `audit/a2a-v1/tck/evidence/phase26/`, `audit/a2a-v1/tck/evidence/phase27/`

## Community Listing Requirements (from official source)

Source: https://a2a-protocol.org/latest/community

Requirements:
1. Spec compliance
2. Published package on standard registry
3. Documentation
4. Tests with CI
5. Apache 2.0 license
6. Active maintenance

Forge status: 5/6 met. License is MIT (FAIL).

## Existing Audit Documentation

- `audit/a2a-v1/protocol/AUDIT-PROTOCOL-MATRIX.md` — Phase 18 protocol audit
- `audit/a2a-v1/tck/AUDIT-TCK-MUST-MATRIX.md` — Phase 26 MUST conformance
- `audit/a2a-v1/tck/AUDIT-TCK-RESULTS.md` — TCK execution results
- `audit/a2a-v1/tck/AUDIT-TCK-REMEDIATION-PLAN.md` — Remediation plan
- `audit/a2a-v1/streaming/AUDIT-STREAMING-SEMANTICS.md` — Streaming investigation