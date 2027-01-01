# RaaSaaD Resilience

**National Web & Knowledge Resilience Platform** — a RaaSaaD service for preserving public web knowledge and providing consent-based backup and recovery services to Iranian websites.

> GitHub is the engineering home of this project. End users and participating websites use services through RaaSaaD web properties and APIs—not GitHub.

## Mission

Keep important, lawfully accessible digital knowledge available during outages, infrastructure failures, accidental deletion, and loss of connectivity to international networks.

## Product areas

- **Web Archive:** versioned snapshots of publicly accessible pages, with source, timestamp, policy and provenance.
- **Digital Library:** discovery and indexing of openly licensed, public-domain, or explicitly authorized books and documents. The initial metadata-only intake and rights-review foundation is implemented; provider synchronization and file ingestion remain future work.
- **Website Backup:** opt-in, authenticated backups for site owners; encrypted in transit and at rest.
- **Recovery:** documented, tested restoration workflows for participating sites.
- **CDN & Package Mirror (in development):** a domestic, version-pinned mirror for eligible public web dependencies (JavaScript, CSS, fonts and package artifacts), with cdnjs catalog synchronization, an npm replication-feed follower, rights review, integrity verification and developer migration guidance. Provider workers remain disabled until reviewed staging activation.
  - Guides: [CDN developer guide](docs/CDN-DEVELOPER-GUIDE.md
- docs/CDN-SITE-AUDIT.md — offline site dependency inventory; zero network requests and no automatic rewrites.
- bin/audit-site-cdn-dependencies.php — scan a local build before migrating external CDN references.
- bin/build-cdn-migration-plan.php — build deduplicated availability requests without network access or source rewrites.), [npm local registry](docs/NPM-LOCAL-REGISTRY.md), [npm tarball validation](docs/NPM-TARBALL-VALIDATION.md), [private npm package file extraction](docs/NPM-PACKAGE-FILE-EXTRACTION.md), [Google Fonts discovery](docs/GOOGLE-FONTS-DISCOVERY.md).
- **Distribution:** resilient delivery of approved public material from multiple independent storage locations.
- **Public API:** stable interfaces for RaaSaaD applications and approved integrations.

## Non-negotiable principles

1. **Consent and rights:** never bypass authentication, paywalls, robots/publisher restrictions, or copyright controls. Private backups require explicit owner authorization.
2. **Security by default:** tenant isolation, least privilege, encryption, audit trails, secret management, and tested restore procedures.
3. **Resilience:** resumable jobs, checksums, immutable/versioned backup manifests, off-site copies, and recovery drills.
4. **No single point of failure:** separate application, metadata, object storage, and backup failure domains.
5. **User-facing through RaaSaaD:** GitHub is not a consumer portal or a dependency of runtime services.
6. **Honest status:** archived copies are not necessarily live/current; display capture time, source, rights status, and integrity state.

## Repository layout

- `api/` — versioned OpenAPI contract
- `src/`, `public/`, `database/` — internal PHP control-plane and archive primitives
- `bin/` — one-shot worker, robots refresh, object audit, CDXJ rebuild and WARC restore commands
- `deploy/` — hardened systemd templates and environment examples (not installed in production)
- `tests/` — API contract, integration, storage, WARC, CDXJ and restore tests
- `docs/` — architecture, threat model, operations and roadmap
- `.github/workflows/` — CI checks

## Current maturity

**Internal prototype only; not production-ready.** Implemented capabilities include authenticated source registration and operator review, tenant DNS ownership challenges, idempotent capture jobs and bounded worker leases, shared per-source rate scheduling with robots policy enforcement, a DNS-pinned HTTPS fetcher, a one-shot capture worker, WARC 1.1 response records, private SHA-256 content-addressed storage, read-only integrity audit, strict WARC verification, rebuildable private CDXJ indexing, scheduled robots refresh templates and a private single-object restore drill.

The systemd units are prepared but not installed or running in production. The repository does not yet provide provider-scheduled digital-library synchronization, binary book ingestion, malware scanning/quarantine, a customer portal inside RaaSaaD, safe archive/library serving endpoints, retention and takedown lifecycle, encrypted tenant backups, full website/database restore, independent replicas, offline recovery bundles or a production deployment. Do not send customer data, secrets, or real backups to this prototype. Do not expose its API or object store publicly.

## Development

See [CDN mirror architecture](docs/CDN-MIRROR-ARCHITECTURE.md), [provider policy matrix](docs/CDN-PROVIDER-MATRIX.md), [jsDelivr metadata adapter](docs/JSDELIVR-METADATA.md), [jsDelivr metadata sync operations](docs/JSDELIVR-METADATA-SYNC.md), [Google Fonts CSS2 discovery](docs/GOOGLE-FONTS-DISCOVERY.md), [CDN developer guide](docs/CDN-DEVELOPER-GUIDE.md), [CDN threat model](docs/CDN-THREAT-MODEL.md), [Control-plane setup](docs/CONTROL-PLANE.md), [Architecture](docs/ARCHITECTURE.md), [Security](SECURITY.md), [Threat model](docs/THREAT-MODEL.md), [Roadmap](docs/ROADMAP.md), and [Operations](docs/OPERATIONS.md).
