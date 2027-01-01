# RaaSaaD Resilience

**National Web & Knowledge Resilience Platform** — a RaaSaaD service for preserving public web knowledge and providing consent-based backup and recovery services to Iranian websites.

> GitHub is the engineering home of this project. End users and participating websites use services through RaaSaaD web properties and APIs—not GitHub.

## Mission

Keep important, lawfully accessible digital knowledge available during outages, infrastructure failures, accidental deletion, and loss of connectivity to international networks.

## Product areas

- **Web Archive:** versioned snapshots of publicly accessible pages, with source, timestamp, policy and provenance.
- **Digital Library:** discovery and indexing of openly licensed, public-domain, or explicitly authorized books and documents.
- **Website Backup:** opt-in, authenticated backups for site owners; encrypted in transit and at rest.
- **Recovery:** documented, tested restoration workflows for participating sites.
- **Distribution:** resilient delivery of approved public material from multiple independent storage locations.
- **Public API:** stable interfaces for RaaSaaD applications and approved integrations.

## Non-negotiable principles

1. **Consent and rights:** never bypass authentication, paywalls, robots/publisher restrictions, or copyright controls. Private backups require explicit owner authorization.
2. **Security by default:** tenant isolation, least privilege, encryption, audit trails, secret management, and tested restore procedures.
3. **Resilience:** resumable jobs, checksums, immutable/versioned backup manifests, off-site copies, and recovery drills.
4. **No single point of failure:** separate application, metadata, object storage, and backup failure domains.
5. **User-facing through RaaSaaD:** GitHub is not a consumer portal or a dependency of runtime services.
6. **Honest status:** archived copies are not necessarily live/current; display capture time, source, rights status, and integrity state.

## Initial delivery sequence

1. Repository foundation, threat model, data classification, CI and operational runbooks.
2. Public-web archive MVP: allowlisted sources, crawl policy, WARC/WACZ-compatible capture strategy, deduplication and metadata.
3. Library MVP: authorized open catalogs, metadata normalization, file validation, OCR/text extraction and full-text indexing.
4. Website backup MVP: site-owner enrollment, scoped credentials, encrypted snapshots, retention policies and restore verification.
5. Multi-site replication, offline recovery bundles, status monitoring and public RaaSaaD interfaces.

## Repository layout

- `docs/` — architecture, security, operations and API contracts
- `services/` — independently deployable service boundaries (added incrementally)
- `infra/` — deployment and infrastructure definitions (added after threat model/review)
- `.github/workflows/` — CI and supply-chain checks

## Current maturity

**Foundation / planning stage. Not production-ready.** Do not send real customer backups, secrets, or personal data to this repository. Do not expose an archive or backup endpoint publicly until authentication, authorization, isolation, encryption, retention, abuse controls and restore tests are implemented.

## Development

See [Architecture](docs/ARCHITECTURE.md), [Security](SECURITY.md), [Roadmap](docs/ROADMAP.md), and [Operations](docs/OPERATIONS.md).
