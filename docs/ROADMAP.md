# Roadmap

## P0 — Foundation
- [x] Establish repository mission and service boundaries.
- [x] Define data classes and minimum security requirements.
- [x] Add CI baseline and operational guidance.
- [ ] Agree on first deployment environment and storage capacity.
- [ ] Threat-model public capture, tenant backup and restore workflows.

## P1 — Public archive MVP
- [ ] Source registry and allowlist.
- [ ] Crawl policy, robots and rate-limit enforcement.
- [ ] Safe fetcher with SSRF and redirect protections.
- [ ] WARC/WACZ-compatible capture and provenance manifest.
- [ ] Content hashing, deduplication and resumable queues.
- [ ] Snapshot viewer inside RaaSaaD (not GitHub).
- [ ] Retention, takedown and rights-management workflow.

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
