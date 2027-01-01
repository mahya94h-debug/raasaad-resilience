# Control-plane development

This is an internal service prototype. It is not a public-facing archive and does not fetch remote pages.

## Requirements

- PHP 8.3+
- Composer 2
- PDO with the SQLite driver for local development

## Local setup

```sh
composer install
export RESILIENCE_SERVICE_TOKEN="$(php -r 'echo bin2hex(random_bytes(32));')"
php bin/migrate.php
php -S 127.0.0.1:8081 -t public public/index.php
```

The default local database is `var/resilience.sqlite`. It is created with restrictive directory permissions. For another PDO database, configure `RESILIENCE_DB_DSN`, `RESILIENCE_DB_USER` and `RESILIENCE_DB_PASSWORD`. The current checked-in schema and integration tests target SQLite; do not assume another driver is production-validated.

## Internal endpoints

- `GET /health/live` — process liveness, no credentials.
- `GET /health/ready` — database readiness, no credentials.
- `POST /v1/sources` — authenticated source registration; new sources always start as `pending_review`.
- `GET /v1/sources` — authenticated source inventory.
- `POST /v1/captures` — authenticated queue request for an active source and relative path.
- `GET /v1/captures/{uuid}` — authenticated capture status.

All non-health endpoints require `Authorization: Bearer <service-token>`. Set a random token with at least 32 characters and deliver it through a secret manager, never source control.

## Current limitations

- No network fetcher or worker is implemented. A queued capture is only a durable request record.
- Source approval is intentionally an operator-controlled state transition; no public self-approval route exists.
- No user-facing RaaSaaD integration, DNS ownership verification, object storage, malware scanning, WARC writer, retention worker or restore workflow exists yet.
- Do not expose this service publicly or store customer backups in it.
