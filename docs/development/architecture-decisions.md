# Architecture Decisions

Recorded architecture decisions for A2A Forge.

## ADR-001: Five-package architecture

**Status:** Accepted

A2A Forge is distributed as five independently installable packages rather
than a single monolithic package. This allows hosts to install only the
dependencies they need and avoids forcing unrelated dependencies on
minimal consumers.

**Rationale:** Core protocol types should have zero runtime dependencies.
Transport, persistence, and server integration are optional concerns.

## ADR-002: Core has zero dependencies

**Status:** Accepted

`a2a-forge/core` depends only on PHP ≥ 8.3. No framework, no PSR, no HTTP
client, no persistence layer.

**Rationale:** Maximum portability. Core can be used in any PHP application
regardless of framework or transport stack.

## ADR-003: No inferred similarity for traceability

**Status:** Accepted

Generated or derived artifacts always carry an explainable derivation path.
Traceability is never inferred from textual similarity alone.

**Rationale:** Prevents incorrect assumptions about relationships between
protocol concepts based on similar descriptions.

## ADR-004: Zensical for documentation

**Status:** Accepted

Zensical v0.1.7 is used for the documentation website instead of Material
for MkDocs (which entered maintenance mode with EOL May 5, 2027).

**Rationale:** Actively maintained successor from the same team, MIT
licensed, same feature set, no end-of-life risk.

## ADR-005: F-A9 lossless state mapping

**Status:** Accepted

Unknown remote A2A states are mapped to `failed` while preserving the raw
remote state in metadata.

**Rationale:** No information is lost when remote servers return states
outside the nine-state matrix.

## ADR-006: Streaming delivers artifactUpdate frames

**Status:** Accepted

Agent text during streaming is delivered as `artifactUpdate` frames rather
than conversational `message` frames.

**Rationale:** Universal conversational streaming interop is complex and
deferred. artifactUpdate frames provide a working subset today.

## ADR-007: No auto-publish in distribution

**Status:** Accepted

`scripts/distribution/split-packages.sh` performs subtree splits and
metadata assembly but never auto-pushes or publishes. Push is explicit
(`--push` flag).

**Rationale:** Prevents accidental publication. CI validates splits without
publishing.

## Related documentation

- [Package Overview](../packages/index.md) — five-package architecture details
- [Architecture](../concepts/architecture.md) — system architecture and design principles
- [A2A Protocol](../concepts/a2a-protocol.md) — protocol specification summary
- [Distribution](../distribution/) — package split and publication process
