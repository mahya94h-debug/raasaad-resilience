# Threat model — CDN and package mirror

## Scope

This threat model covers catalog discovery, upstream ingestion, artifact validation, metadata, object storage, public distribution and developer-facing catalog APIs. The mirror is read-only for public consumers and never operates as an arbitrary URL proxy.

## Assets

- Integrity and availability of JavaScript, CSS, fonts, source maps and package artifacts.
- Package coordinates, version manifests, SRI hashes and provenance.
- License/attribution evidence and takedown state.
- Provider credentials (where required), signing keys, operator credentials and audit logs.
- Object-store capacity, bandwidth and availability during international outages.

## Threats and controls

| Threat | Required controls |
|---|---|
| SSRF or DNS rebinding in ingestion | Provider host allowlists, DNS answer classification, pinned connections, redirect revalidation, no ambient proxy, restricted egress |
| Open-proxy abuse | Public API accepts catalog coordinates only; never accepts arbitrary absolute URLs |
| Malicious or compromised upstream package | Quarantine, hash verification, malware scanning where meaningful, package metadata validation, no lifecycle scripts/build execution, provenance and revocation |
| Dependency confusion / namespace collision | Canonical provider namespace, exact coordinate grammar, source identity stored with package name, no implicit cross-registry fallback |
| Archive traversal / decompression bomb | Bounded streaming validation, path normalization, entry count/size/ratio limits, no unsafe extraction |
| License infringement | Fail-closed rights gate, per-artifact license evidence, notices, review and takedown process |
| Mutable tag or supply-chain substitution | Immutable version/ref manifests, upstream digest comparison when available, SHA-256 and SRI computed over stored bytes |
| Cache poisoning | Immutable artifact keys, metadata/object digest binding, no untrusted cache-key normalization, strict content-type and response headers |
| Cross-origin script abuse | Explicit CORS policy, correct MIME, nosniff, CSP guidance, rate limits and abuse reporting |
| Storage exhaustion / bandwidth abuse | Provider/package/global quotas, admission control, concurrency caps, retention policy and monitoring |
| Outage dependency on upstream | Fully local read path, local metadata/index and no origin fallback on cache miss |
| Rights revocation or malware discovery | Immediate quarantine/denylist, purge propagation, audit trail and re-verification before reinstatement |

## Release gates

No public artifact serving until route authorization, immutable object/manifest binding, content headers, CORS, rate limits, rights/takedown handling, storage quotas, integrity tests and outage-mode tests are implemented. Production launch additionally requires capacity/load tests, replication, backup/restore drills, monitoring and security review.

## npm candidate-specific safeguards

The npm candidate stage reads only previously stored metadata and has no network access. It creates at most 25 candidates per package per snapshot and 100 package snapshots per invocation. It requires exact package/version identity, a registry.npmjs.org HTTPS tarball URI, and valid SHA-256/SHA-384/SHA-512 SRI; SHA-1-only candidates are skipped. All candidates remain rights-pending. If an already-seen immutable version changes its source URI or SRI, pending candidates are quarantined and an audit event is recorded; existing verified bytes are never silently replaced. Actual tarball transfer remains blocked until a separate streaming archive-validation and security stage is implemented.
\n## Streaming npm transfer and archive checks\n\nThe npm tarball transfer primitive streams to a private file with a 100 MiB hard ceiling, exact registry host allowlisting, pinned public DNS, TLS verification, no ambient proxy and same-origin-only redirects. The validator inspects gzip/tar without extraction and bounds member count, per-member bytes, total expanded bytes and compression ratio; it rejects traversal, duplicate/case-colliding paths, links, special files and unsupported tar entry types. These primitives do not authorize a download or publication. SRI verification, fail-closed scanning, rights re-check and immutable object publication remain mandatory before an artifact can become available.\n