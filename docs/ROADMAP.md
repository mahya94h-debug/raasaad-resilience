# Roadmap

## P0 — Foundation
- [x] Establish repository mission and service boundaries.
- [x] Define data classes and minimum security requirements.
- [x] Add CI baseline and operational guidance.
- [x] Threat-model public capture, tenant backup and restore workflows.
- [ ] Agree on first deployment environment and storage capacity.

## P1 — Public archive MVP
- [x] Versioned internal API contract and threat model.
- [x] Authenticated source registry with explicit rights basis and pending-review default.
- [x] Durable capture request records with idempotency and approved-source gate.
- [x] Operator workflow for source review, pause and rejection (takedown API is included as rejection; public takedown request intake remains future work).
- [x] Tenant-scoped DNS TXT domain ownership verification with expiring challenges.
- [x] Shared database-backed per-source request spacing across concurrent workers.\n- [ ] Integrate robots policy and crawl-delay into worker scheduling.
- [x] Conservative IPv4/IPv6 public-address classifier for SSRF validation.\n- [ ] Safe fetcher with DNS pinning, SSRF and redirect protections.
- [ ] WARC/WACZ-compatible capture, provenance manifest and SHA-256 integrity.
- [x] Capture worker lease, stale-token protection and bounded retry lifecycle.\n- [ ] Object integration, deduplication and resumable byte transfer.
- [ ] Snapshot viewer inside RaaSaaD (not GitHub).
- [ ] Retention and rights-management workflow.

## P2 — Open digital library
- [ ] Authorized/open catalog connectors.
- [ ] ISBN/DOI and metadata normalization.
- [ ] File validation, malware scanning and OCR.
- [ ] Full-text extraction and language detection.
- [ ] License/provenance display and takedown workflow.
- [ ] Public search integration for eligible materials.

## P3 — Website backup and recovery
- [ ] Site-owner enrollment and domain control verification.
- [ ] Scoped backup agent/API and credential rotation.
- [ ] Encrypted, tenant-isolated snapshots.
- [ ] Database + file backup consistency strategy.
- [ ] Retention, restore approval and audit trail.
- [ ] Automated restore verification in isolated staging.

## P4 — National-scale resilience
- [ ] Independent storage sites and replication.
- [ ] Offline recovery bundles and tested restore without global internet.
- [ ] Capacity planning, quotas, abuse controls and service status.
- [ ] Public API, developer docs and service-level objectives.
- [ ] External security review and disaster-recovery exercise.

No phase is production-ready merely because its code is merged. Security gates and recovery tests are release requirements.
