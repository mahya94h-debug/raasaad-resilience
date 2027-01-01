# Roadmap

The checklist below reflects the code currently in `main`. A merged implementation is not a production deployment or a release approval.

## P0 — Foundation

- [x] Establish repository mission, data classes and service boundaries.
- [x] Define initial threat model and security invariants.
- [x] Add CI, API contract tests and operational documentation.
- [x] Implement authenticated source registry, rights basis and operator review.
- [x] Implement tenant-scoped DNS TXT domain ownership verification.
- [ ] Select and approve an isolated staging/production topology, storage capacity and data-residency plan.
- [ ] Establish managed secrets, monitoring, on-call ownership and incident procedures.

## P1 — Public archive MVP

- [x] Versioned internal API contract and source/capture lifecycle.
- [x] Idempotent capture requests and bounded worker leases with stale-token protection.
- [x] Shared database-backed per-source request spacing across concurrent workers.
- [x] Robots policy ingestion, crawl-delay enforcement and scheduled refresh command.
- [x] Public IPv4/IPv6 address policy and SSRF-safe pinned HTTPS fetcher with redirect validation.
- [x] One-shot capture worker for approved source/path pairs.
- [x] WARC 1.1 response records with provenance and SHA-256 block/payload digests.
- [x] Private content-addressed object storage and read-only integrity audit.
- [x] Strict WARC record verification and bounded-memory rebuildable CDXJ index.
- [x] Hardened systemd templates for worker, robots refresh, audit and index rebuild.
- [x] Private single-object WARC payload restore drill with provenance manifest.
- [ ] Deploy to isolated staging and complete firewall, capacity, monitoring and restore validation.
- [ ] Add malware scanning/quarantine and content-type safety policy.
- [ ] Build authorized, tenant-aware archive retrieval and safe serving API.
- [ ] Integrate the user-facing archive experience inside RaaSaaD (never GitHub).
- [ ] Implement retention, deletion, takedown intake and rights re-evaluation.
- [ ] Add resumable transfer and storage replication across independent failure domains.

## P2 — Open digital library

- [ ] Authorized/open catalog connectors.
- [ ] ISBN/DOI and metadata normalization.
- [x] Private PDF intake gate with size/signature checks, quarantine, fail-closed ClamAV scanning and private object storage.
- [x] Bounded, non-extracting EPUB ZIP/container validation with path, symlink, XML and decompression-limit checks.
- [x] EPUB intake through rights approval, quarantine, bounded container validation, fail-closed malware scan and private object storage.
- [x] Bounded EPUB XHTML-to-text extraction with source-member provenance and active-element exclusion.
- [x] Persist bounded EPUB extracted text with provenance, content hashes, script hints and transactional search-index outbox.
- [x] Sandboxed PDF text extraction with CPU, memory, wall-clock, page, output and persistence ceilings.
- [x] Sandboxed OCR fallback for image-only PDFs with bounded rasterization, fixed language packs, per-page and total resource budgets.
- [x] Durable OpenSearch reconciliation with bounded multi-get, resumable cursor, global lease and rights/scan purge repair.
- [ ] Language identification and rights-aware public search.
- [ ] Language detection, provenance/license display and takedown workflow.
- [x] Transactional text-index outbox with leased worker, retry ceiling, stale-lease protection and strict-TLS OpenSearch bulk writer.
- [x] Separate rights-revocation index purge queue with leases, retry handling and re-approval reindex reconciliation.
- [ ] PDF/OCR extraction, robust language identification, OpenSearch reconciliation and rights-aware reader search.

## P3 — Website backup and full recovery

- [ ] Site-owner enrollment and domain control verification.
- [ ] Scoped backup agent/API, consent and credential rotation.
- [ ] Encrypted, tenant-isolated file and database snapshots.
- [ ] Database + file backup consistency strategy.
- [ ] Retention, restore approval and auditable recovery workflow.
- [ ] Full website/database restore verification in isolated staging.

## P4 — National-scale resilience

- [ ] Independent storage sites, replication and corruption/deletion protection.
- [ ] Offline recovery bundles and tested restore without global internet or GitHub.
- [ ] Capacity planning, quotas, abuse controls and service status.
- [ ] Public API, developer docs and service-level objectives.
- [ ] External security review and disaster-recovery exercise with measured RPO/RTO.

No phase is production-ready merely because its code is merged. Security gates and recovery tests are release requirements.


## P5 — RaaSaaD CDN & package mirror (new priority track)

The detailed architecture and provider policy live in [CDN mirror architecture](CDN-MIRROR-ARCHITECTURE.md) and [provider matrix](CDN-PROVIDER-MATRIX.md). The digital-document library remains a separate product area.

- [x] Define the product boundary, immutable URL model, provider-adapter contract, coverage metrics and outage-mode requirements.
- [x] Define initial provider inventory and fail-closed rights/redistribution policy.
- [x] Define developer migration guide and security threat model.
- [x] Add disabled-by-default provider registry, strict HTTPS source-host allowlists and normalized catalog/ingestion schema.
- [x] Implement provider connector interfaces and normalized package/artifact coordinate schema.
- [x] Implement read-only cdnjs official catalog adapter with bounded responses, exact-version manifests and SRI validation.
- [x] Implement idempotent, bounded cdnjs metadata synchronization into the artifact catalog; keep rights pending and providers disabled by default.
- [x] Implement full cdnjs catalog discovery with deterministic ordering, durable per-library checkpoints, bounded batches, idempotent resume and scheduled systemd templates (staging activation pending).
- [x] Implement the official npm replication change-feed follower with opaque sequence checkpoints, transactional package-ID queueing, deletion handling and bounded scheduled batches (activation pending).
- [x] Fetch bounded abbreviated npm packuments separately from `registry.npmjs.org`, validate package/version/dependency/tarball metadata and persist immutable snapshots; tarball ingestion and rights approval remain separate.
- [x] Add a bounded jsDelivr exact-version metadata adapter for npm/scoped npm and GitHub package file manifests, hashes and npm entrypoints; no global catalog crawl or auto-ingestion.
- [x] Add an explicit-family Google Fonts CSS2 connector and durable family snapshots that create version-pinned, rights-pending WOFF2 asset candidates without downloading binaries or auto-approving licenses.
- [x] Route Google Fonts WOFF2 candidates through operator rights review, the shared fail-closed ingestion queue and host-restricted local binary delivery.
- [x] Generate local Google Fonts CSS2 stylesheets from verified local WOFF2 assets; fail closed until every face in the exact snapshot is approved, verified and present.
- [x] Add a read-only family availability endpoint that reports per-face local state and withholds stylesheet URLs until every face is verified.
- [ ] Add an operator-keyed, checkpointed Google Fonts family catalog sync and family-level license evidence review; this requires a managed Google Fonts Developer API key and a rights-evidence workflow.
- [x] Connect exact npm tarball candidates to a durable jsDelivr metadata queue with leases, bounded retries, file manifests, sizes, SHA-256 metadata hashes and entrypoint snapshots; no bytes or rights are auto-approved.
- [ ] Add privacy-preserving, opt-in participating-site dependency observations.
- [ ] Add popularity-based prioritization using consented observations, provider health and storage budgets.
- [x] Implement operator-only rights review queue with fail-closed license evidence, attribution, deny and revocation decisions.
- [ ] Implement provider-specific license evidence, attribution and takedown policy records.
- [x] Implement approval-triggered, leased and retryable cdnjs ingestion jobs with stale-lease protection, bounded attempts and rights-revocation cancellation.
- [x] Add separate npm replication, metadata, tarball and package-file ingestion workflows with file-level operator rights review.
- [ ] Complete per-provider rate/storage quotas, dead-letter operations and cache-purge propagation.
- [x] Implement rights-gated cdnjs artifact ingestion with private quarantine, ClamAV fail-closed scanning, SRI verification and SHA-256 content-addressed storage.
- [x] Add bounded streaming npm tarball fetch and gzip/tar structural validation primitives (no automatic downloads).
- [x] Add an opt-in callback-based npm package file extraction primitive using random private quarantine files, revalidation, PAX/GNU long-name support and guaranteed temp cleanup.
- [x] Add independent operator rights review for extracted npm static files, including file-level license evidence, attribution, deny/revoke and audit.
- [x] Publish individually approved npm static files through immutable jsDelivr-compatible URLs with parent-rights revalidation, private object verification and bounded revocation-aware caching.
- [x] Add a batch npm static-file availability API that exposes local URLs and SRI only for fully verified, independently approved files.
- [x] Add exact cdnjs artifact availability checks so offline site-audit candidates can be verified by package, version and file path before migration.
- [x] Add an explicit operator command to discover exact older cdnjs versions outside the rolling latest-version window without downloading or approving assets.
- [x] Add exact npm package-file availability inventory for independently approved local files.
- [ ] Add full npm dependency-graph closure reporting and npm CLI outage integration tests.
- [x] Integrate safe extraction with private content-addressed storage, per-file scanning, strict package/global quotas and rights-pending file records; no public delivery.
- [x] Add file-level rights review and local jsDelivr-compatible static-file URLs, with parent-package revocation checks and bounded caching.
- [x] Add operator-gated npm tarball ingestion with strong SRI verification, package-manifest identity binding, fail-closed ClamAV scanning and private SHA-256 object storage; public npm registry delivery remains pending.
- [x] Implement rights-gated immutable npm tarball object publication with strong SRI, package-coordinate and private-object digest verification.
- [x] Implement read-only npm-compatible packument and exact tarball routes with scoped package support, local-only version filtering, rewritten tarball URLs, local integrity metadata, ETags and no upstream fallback.
- [x] Add a bounded npm availability API and privacy-preserving package-lock v2/v3 migration planner/CLI; existing lockfiles are rewritten only for exact locally verified versions.
- [ ] Add full dependency-graph closure reporting, npm CLI `npm ci` outage integration tests, cache purge propagation and catalog/object reconciliation.
- [ ] Implement catalog-to-object integrity reconciliation and orphan-object accounting.
- [x] Add idempotent npm tarball candidate discovery with exact source and strong SRI checks; candidates remain rights-pending and no bytes are downloaded.
- [x] Define portability, interoperability, migration rollback and independent-mirror exit guarantees.
- [x] Implement read-only cdnjs local delivery (GET/HEAD, conditional ETag, MIME, CORS, nosniff and bounded cache) through Nginx internal object redirects; no origin fallback.
- [ ] Complete production range/load verification, purge propagation and immutable-cache policy for all providers.
- [x] Implement public verified catalog search API and measured status endpoint with no fabricated coverage percentage.
- [x] Publish a Persian developer portal page with search, copy-ready URLs/SRI and migration guidance.
- [x] Publish Persian developer guidance for CDNJS, npm static files and local Google Fonts, plus offline site audit and migration-plan tools.
- [ ] Extend the interactive portal with full script/stylesheet/ESM dependency-graph closure and migration verification.
- [ ] Implement truthful coverage dashboards (catalog, artifact, observed dependency coverage, freshness and integrity denominators).
- [ ] Complete outage-mode, load, abuse, rights-revocation, restore and security tests before any production approval.
- [ ] Provision and verify `cdn.raasaad.ir`, TLS, storage capacity, bandwidth, replication and monitoring only after explicit production approval.
