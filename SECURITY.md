# Security Policy

## Scope and current status

RaaSaaD Resilience is currently at foundation stage and is **not approved for production data**. Do not upload secrets, credentials, private customer data, database dumps, or real backups to GitHub.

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
