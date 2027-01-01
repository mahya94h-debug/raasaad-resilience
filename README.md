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

## Repository layout

- `api/` — versioned OpenAPI contract
- `src/`, `public/`, `database/` — internal PHP control-plane prototype
- `tests/` — API contract and integration tests
- `docs/` — architecture, threat model, operations and roadmap
- `.github/workflows/` — CI checks

## Current maturity

**Internal prototype only; not production-ready.** The service can register sources, verify a tenant's domain through a one-time DNS TXT challenge, review source approval/pause/rejection decisions through a separately credentialed operator API with an append-only audit trail, enqueue idempotent capture requests, and hand approved jobs to separately authenticated workers through expiring leases with stale-token protection and bounded retries. It includes a conservative public-IP classifier for a future SSRF-safe fetcher, but does not resolve or fetch pages, execute a worker, expose a RaaSaaD user portal, or perform website backups/restores. Do not send customer data, secrets, or real backups to this repository. Do not expose its API publicly.

## Development

See [Control-plane setup](docs/CONTROL-PLANE.md), [Architecture](docs/ARCHITECTURE.md), [Security](SECURITY.md), [Threat model](docs/THREAT-MODEL.md), [Roadmap](docs/ROADMAP.md), and [Operations](docs/OPERATIONS.md).
