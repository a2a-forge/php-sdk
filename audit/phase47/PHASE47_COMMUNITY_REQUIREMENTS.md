# Phase 47 — Community Listing Requirements

## Source

Official A2A Community Hub: https://a2a-protocol.org/latest/community

Requirements (from official source):
> Spec compliance, published package on standard registry, documentation, tests with CI, Apache 2.0 license, and active maintenance.

Additional source: https://agent2agent.info/docs/community (community-maintained page):
> Listed SDKs must follow the specification, be published to a standard package registry, include documentation and CI-run tests, use the Apache 2.0 license, and be actively maintained.

## Requirements Checklist

| # | Requirement | A2A Forge Status | Evidence |
|---|---|---|---|
| 1 | Spec compliance | ⚠️ Partial | 35/115 MUST pass; 19 FAIL; 38 SKIPPED; 7 MANUAL; 16 NOT TESTED |
| 2 | Published package on standard registry | ✅ Pass | All 5 packages published on Packagist (1.0.1) |
| 3 | Documentation | ✅ Pass | docs/ site with installation, quick-start, guides, API reference |
| 4 | Tests with CI | ✅ Pass | PHPUnit tests for all packages; GitHub Actions CI (PHP 8.3, 8.4) |
| 5 | Apache 2.0 license | ❌ FAIL | MIT license (BLOCKER) |
| 6 | Active maintenance | ✅ Pass | Recent development, CI, published releases |

## Submission Process

Open an issue on https://github.com/a2aproject/A2A/issues/new?title=Community%20SDK%20Submission with a link to the repository and published package.

## Additional Requirements from A2A Specification (v1.0)

The A2A specification (https://a2a-protocol.org/latest/specification/) defines protocol requirements including:
- Agent Card at `/.well-known/agent-card.json` (or `/.well-known/agent.json`)
- JSON-RPC 2.0 and HTTP+JSON bindings
- Task lifecycle with 9 states
- Streaming via Server-Sent Events
- Push notification support (optional)
- Authentication via security schemes in Agent Card
- Version negotiation via `A2A-Version` header

## Verified URLs

- Community Hub: https://a2a-protocol.org/latest/community
- Community SDK submission: https://github.com/a2aproject/A2A/issues/new?title=Community%20SDK%20Submission
- A2A Specification: https://a2a-protocol.org/latest/specification/
- A2A TCK: https://github.com/a2aproject/a2a-tck
- Packagist: https://packagist.org/packages/a2a-forge/*