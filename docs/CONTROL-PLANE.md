# Control-plane development

This is an internal service prototype. It is not a public-facing archive and does not fetch remote pages.

## Requirements

- PHP 8.3+
- PDO with the SQLite driver for local development

## Local setup

```sh
export RESILIENCE_SERVICE_TOKEN="$(php -r 'echo bin2hex(random_bytes(32));')"
php bin/migrate.php
php -S 127.0.0.1:8081 -t public public/index.php
```

No third-party PHP packages are required. The runtime uses PHP's PDO extension and a small built-in PSR-4 bootstrap. The default local database is `var/resilience.sqlite`. It is created with restrictive directory permissions. For another PDO database, configure `RESILIENCE_DB_DSN`, `RESILIENCE_DB_USER` and `RESILIENCE_DB_PASSWORD`. The current checked-in schema and integration tests target SQLite; do not assume another driver is production-validated.

## Internal endpoints

- `GET /health/live` — process liveness, no credentials.
- `GET /health/ready` — database readiness, no credentials.
- `POST /v1/sources` — authenticated global source registration; new sources always start as `pending_review`.
- `POST /v1/tenants/{tenantId}/site-claims` — create a DNS TXT ownership challenge (maximum 10 pending claims per tenant).
- `GET /v1/tenants/{tenantId}/site-claims` — list up to 50 claims owned by that tenant.
- `GET /v1/tenants/{tenantId}/site-claims/{claimId}` — read a claim within its tenant boundary.
- `POST /v1/tenants/{tenantId}/site-claims/{claimId}/verify` — verify the exact TXT token and create a tenant-owned source in `pending_review`.
- `GET /v1/sources` — authenticated source inventory.
- `POST /v1/captures` — authenticated queue request for an active source and relative path.
- `GET /v1/captures/{uuid}` — authenticated global-source capture status.
- `GET /v1/tenants/{tenantId}/captures/{uuid}` — tenant-scoped capture status.
- `POST /v1/worker/captures/claim` — claim one queued or expired capture using the dedicated worker credential.
- `POST /v1/worker/captures/{uuid}/complete` — complete a current lease with a SHA-256 digest.
- `POST /v1/worker/captures/{uuid}/fail` — release a failed lease for retry or terminally fail it after five attempts.

Service, operator and worker routes use separate bearer credentials: `RESILIENCE_SERVICE_TOKEN`, `RESILIENCE_OPERATOR_TOKEN` and `RESILIENCE_WORKER_TOKEN`. Each must be independently random, at least 32 characters, and delivered through a secret manager, never source control. Operator and worker credentials are not interchangeable with the service credential.

## Worker lease lifecycle

Workers claim one active-source capture for a bounded 30–900 second lease. Claims reserve a shared per-source request slot using the stricter of the source's configured maximum requests per minute and its stored robots crawl-delay policy (0–300 seconds), so concurrent workers cannot independently exceed the source-level schedule. The robots delay is trusted control-plane state; it is not accepted from worker claim payloads. Only a SHA-256 hash of the random lease token is stored. Expired leases can be reclaimed, stale tokens cannot complete or fail a reclaimed job, and failures are retried up to five attempts. A source paused during a lease cannot be completed; the lease must expire or be abandoned and the source must be resumed before another claim. The worker must independently verify the final bytes and persist them to approved private storage before calling completion. The API does not perform that storage operation.

## Private content-addressed storage primitive

`ContentAddressedFilesystemStore` provides immutable SHA-256-addressed objects under a private filesystem root. Writes stream through a size limit into a temporary file, calculate the digest while writing, then atomically publish the object under a two-character shard directory. Duplicate bytes deduplicate to the same object. Reads verify the digest before returning a stream.

The configured root must be outside every web-served document root and writable only by the dedicated service account. This primitive does not provide authorization, encryption at rest, malware scanning, retention/deletion policy, replication, or WARC packaging; callers must not expose object paths directly or serve unscanned content.

## Current limitations

- Worker lease/acknowledgement endpoints are implemented, but no network fetcher or running worker is included. A leased capture is still only a job record; it does not fetch or store page bytes.
- Source approval is intentionally an operator-controlled state transition; DNS ownership proof does not auto-approve capture. The TXT challenge is one-time, expires after 24 hours, and only its SHA-256 hash is stored.
- Robots policy ingestion is available through a dedicated operator-authenticated endpoint for an already-fetched document. Required-robots sources fail closed until an available policy is ingested; the endpoint stores the bounded document, its digest and check time, and parsed crawl delay. Worker claims are blocked until required policy is available, and queued paths disallowed by the stored rules are rejected before leasing. Network retrieval, DNS pinning, redirect validation and bounded cache refresh remain responsibilities of the future SSRF-safe fetcher.
- No user-facing RaaSaaD integration, malware scanning, WARC writer, retention worker or restore workflow exists yet. The DNS claim API is internal and must only be called by RaaSaaD after authenticating the user and binding tenantId to that user's immutable account ID.
- Do not expose this service publicly or store customer backups in it.


## One-shot capture worker

The repository now includes a one-lease worker command at `php bin/worker-once.php`. It claims at most one lease, fetches the approved host/path through `SafeHttpFetcher`, wraps the response in a WARC 1.1 response record, writes the record to the private content-addressed store, and acknowledges the SHA-256 digest of the complete WARC object. Fetch/storage failures are reported through the lease failure endpoint using bounded error codes. A lost completion response leaves the immutable object in place; a later retry deduplicates by digest.

Required worker environment:

- `RESILIENCE_CONTROL_PLANE_URL`: HTTPS origin of the private control plane (port 443).
- `RESILIENCE_WORKER_TOKEN`: dedicated worker credential, distinct from service and operator credentials.
- `RESILIENCE_OBJECT_STORE_ROOT`: private writable object-store directory outside all web document roots.

The command is intentionally one-shot so a service manager can supervise/restart it and apply process-level resource limits. It does not configure firewall rules, create a systemd unit, scan malware, serve archived content or deploy itself. Keep worker egress restricted to the control-plane endpoint and public HTTPS destinations; the network firewall remains an independent SSRF control.
