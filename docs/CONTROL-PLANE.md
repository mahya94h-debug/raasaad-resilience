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

All non-health endpoints require `Authorization: Bearer <service-token>`. Set a random token with at least 32 characters and deliver it through a secret manager, never source control.

## Private content-addressed storage primitive

`ContentAddressedFilesystemStore` provides immutable SHA-256-addressed objects under a private filesystem root. Writes stream through a size limit into a temporary file, calculate the digest while writing, then atomically publish the object under a two-character shard directory. Duplicate bytes deduplicate to the same object. Reads verify the digest before returning a stream.

The configured root must be outside every web-served document root and writable only by the dedicated service account. This primitive does not provide authorization, encryption at rest, malware scanning, retention/deletion policy, replication, or WARC packaging; callers must not expose object paths directly or serve unscanned content.

## Current limitations

- No network fetcher or worker is implemented. A queued capture is only a durable request record.
- Source approval is intentionally an operator-controlled state transition; DNS ownership proof does not auto-approve capture. The TXT challenge is one-time, expires after 24 hours, and only its SHA-256 hash is stored.
- No user-facing RaaSaaD integration, malware scanning, WARC writer, retention worker or restore workflow exists yet. The DNS claim API is internal and must only be called by RaaSaaD after authenticating the user and binding tenantId to that user's immutable account ID.
- Do not expose this service publicly or store customer backups in it.
