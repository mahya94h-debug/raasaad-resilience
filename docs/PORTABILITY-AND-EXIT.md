# Portability, interoperability and exit guarantees

RaaSaaD is a resilience mirror, not a mandatory intermediary. No website should become unable to operate because it stops using RaaSaaD.

## Non-negotiable principles

1. **Open interfaces:** publish versioned HTTP APIs and standards-based metadata. Do not require a proprietary SDK, account, cookie, token or RaaSaaD-specific build tool for public artifact reads.
2. **Exact versions:** production dependency URLs must pin exact versions and immutable digests. Floating tags and ranges are discovery conveniences only.
3. **No silent mutation:** never rewrite, minify, transpile, patch or replace bytes at an immutable URL. A changed artifact gets a new immutable coordinate and digest.
4. **No request-path origin fallback:** during an outage, public reads use local verified objects only. A miss returns a clear local error, not a hidden international fetch.
5. **No forced migration:** customers retain their original lockfiles and package manifests. Migration instructions must be reversible and include a tested rollback to the original registry or another mirror.
6. **No exclusivity:** do not require exclusive hosting, domain delegation, DNS takeover, or removal of upstream integrity checks.
7. **Portable data:** package coordinates, metadata, provenance, license evidence, digests and object bytes must be exportable in documented, machine-readable formats without a proprietary database dependency.
8. **Independent operation:** document a reproducible self-hosted mirror and a path to replicate the object store and catalog to another operator or domestic region.
9. **Transparent governance:** publish service limits, availability, measured coverage, retention, takedown policy, incident history and change log. Do not claim a package is mirrored unless its exact bytes and rights state are verified.
10. **Privacy by default:** do not build per-site dependency profiles or publish customer domains. Aggregate opt-in telemetry only, with a stated retention and deletion policy.

## Migration and exit

- Keep the original package name, exact version, lockfile integrity and dependency graph.
- Prefer standard npm registry configuration for package-manager traffic once the npm-compatible registry surface is implemented.
- For static CDN assets, use explicit version-pinned URLs and Subresource Integrity where supported.
- Provide a generated mapping file from old URLs to RaaSaaD URLs and a reverse mapping file for rollback.
- Provide an export bundle containing a portable JSON manifest, original package tarballs/asset bytes, license/notice files, provenance and SHA-256/SRI digests.
- A customer must be able to change registry/host configuration and continue with the same upstream dependency versions; no dependency may import a RaaSaaD-only runtime.

## Not yet implemented

These are product requirements, not claims about current capabilities: portable export bundles, npm-compatible registry endpoints, multi-operator replication, public service-level reports, customer self-service migration/rollback tooling, and independent mirror bootstrap.
