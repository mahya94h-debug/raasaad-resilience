# Security Policy

## Scope and current status

RaaSaaD Resilience currently contains an internal control-plane prototype. It is **not approved for production data** and must not be exposed as a public service. Do not upload secrets, credentials, private customer data, database dumps, or real backups to GitHub.

## Reporting

Report suspected vulnerabilities privately to the RaaSaaD maintainers through an approved private security channel. Do not publish exploit details or customer data in public issues.

## Required controls before production

- Strong authentication and per-tenant authorization on every operation.
- Tenant-isolated storage namespaces and encryption keys.
- TLS in transit; envelope encryption at rest with managed key rotation.
- No secrets in source control, logs, URLs, or backup manifests.
- Append-only audit events for access, export, deletion and restore.
- Malware and archive-bomb scanning; strict file type and size limits.
- SSRF-resistant URL fetching: block loopback, link-local, private, metadata and reserved ranges; revalidate DNS and every redirect.
- Rate limits, quotas, abuse reporting and operator kill switches.
- Retention, deletion, legal hold and data-subject workflows.
- Restore drills, integrity verification and incident response runbooks.

## Data handling

Public web captures, openly licensed library items, and private website backups are separate data classes. Private backups must never be indexed by public search or exposed through public archive endpoints.

## Prototype-specific safeguards

- All source and capture operations require a service bearer credential of at least 32 characters.
- New sources are created as `pending_review`; no public approval endpoint exists.
- Capture requests require an approved source ID and a relative path; arbitrary absolute URLs are rejected.
- Tenant domain claims use a one-time DNS TXT challenge; only a hash of the token is stored, the challenge expires after 24 hours, and pending claims are capped per tenant.
- Capture requests and status reads enforce tenant ownership for tenant-owned sources.
- The prototype has no outbound HTTP fetcher and therefore cannot yet retrieve remote pages.
- Do not treat these controls as a substitute for network isolation, per-tenant authorization or production security review.
