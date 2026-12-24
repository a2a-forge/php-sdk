# Phase 47.1 — License Verification

## Official Source

**URL**: https://a2a-protocol.org/latest/community

**Exact wording** (from the community page):
> "Requirements: Spec compliance, published package on standard registry, documentation, tests with CI, Apache 2.0 license, and active maintenance."

## Verification

### Is Apache-2.0 mandatory?

**Yes.** The official A2A community page explicitly lists "Apache 2.0 license" as a requirement for community SDK listing. This is not optional.

### Does it apply to every package or only the submitted project?

The requirement applies to the **project** being submitted. A2A Forge is a single project (monorepo) with five packages. All packages would need to be under Apache-2.0 for the project to qualify.

### Are there exceptions or alternative licensing arrangements?

No exceptions found in the official documentation. The A2A Protocol itself is licensed under Apache-2.0 (Linux Foundation). The community listing page does not mention any alternative licensing arrangements.

### Additional evidence

- A2A Protocol website footer: "Copyright 2026 The Linux Foundation. Licensed under the Apache License 2.0."
- All official A2A SDKs (Python, Go, Java, JS, .NET, Rust) are under a2aproject GitHub organization and use Apache-2.0.
- The A2A spec states: "SDK language bindings... MUST be regenerated from the proto" — implying conformance with the project's licensing.

## Current State

- A2A Forge LICENSE: MIT License (Copyright 2026 A2A Forge contributors)
- All five package repositories: MIT License (distributed from monorepo root)

## Conclusion

**Apache-2.0 is mandatory** for A2A community listing. A2A Forge currently uses MIT. This is a confirmed blocker that must be resolved before submission. No legal assumptions were made — the requirement is explicitly stated on the official community page.