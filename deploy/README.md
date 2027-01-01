# Hardened systemd runtime templates

These files package the existing one-shot commands for a Linux host using systemd. They do not install the application, create credentials, configure a firewall, run database migrations, or deploy anything. The current RaaSaaD production search/crawler host is not an approved target by virtue of these templates existing.

## Layout and identities

- Application: `/opt/raasaad-resilience/current`, deployed read-only by the release owner.
- Private objects: `/var/lib/raasaad-resilience/objects`, never below a document root.
- Configuration: `/etc/raasaad-resilience/*.env`, root-owned and readable only by the matching service identity.
- Worker: `raasaad-resilience-worker`, may write objects and reach HTTPS endpoints.
- Robots operator: `raasaad-resilience-operator`, owns a separate database identity and operator token.
- Auditor: `raasaad-resilience-auditor`, can read objects through the shared group and has no network address families.
- Indexer: `raasaad-resilience-indexer`, can read objects and write only the private CDXJ index directory; it has no network address families.
- Restorer: `raasaad-resilience-restorer`, can read objects and write only to a private restore staging directory; it has no network address families.
- PDF extractor: `raasaad-resilience-pdf`, can read objects and write only to its private temporary workspace; it has no network access and is constrained by systemd cgroups and process resource limits.

The object-store auditor group is the only shared data permission: the worker owns the root and shard directories (0750/02750), objects are 0640, and the auditor receives read/traverse only. The audit service also mounts the object store read-only and has no network address families. Do not add the operator to the auditor group.

## Preconditions

1. Use a dedicated, isolated host or VM with supported PHP 8.3, PDO, JSON and cURL extensions.
2. Provision the control-plane API separately behind TLS and a private access boundary. The worker template assumes it already exists and is reachable at the configured HTTPS hostname.
3. Validate database engine/schema compatibility and apply migrations through a separately reviewed change. Do not run migrations as part of service startup.
4. Decide object-store capacity, filesystem, backup/replication, quotas, monitoring, retention and restore procedures before accepting captures.
5. Configure host firewall egress separately. Worker needs DNS and HTTPS to the control plane and public source sites. Permit only required destinations where feasible, and deny private, loopback, link-local, metadata and other prohibited ranges. Systemd's `RestrictAddressFamilies` limits address families, not destination IPs. The fetcher validates DNS answers and pins connections, but host egress controls remain mandatory.
6. Confirm the OS trust store validates the control-plane TLS certificate. Do not disable peer or hostname verification.

## Provisioning (manual, review each command)

Run as root on the isolated target only:

```sh
# Application release is expected to be installed separately, root-owned and read-only.
test -x /opt/raasaad-resilience/current/bin/worker-once.php

systemd-sysusers /opt/raasaad-resilience/current/deploy/sysusers.d/raasaad-resilience.conf
systemd-tmpfiles --create /opt/raasaad-resilience/current/deploy/tmpfiles.d/raasaad-resilience.conf

install -d -o root -g root -m 0755 /etc/raasaad-resilience
install -o root -g raasaad-resilience-worker -m 0640 deploy/env/worker.env.example /etc/raasaad-resilience/worker.env
install -o root -g raasaad-resilience-operator -m 0640 deploy/env/operator.env.example /etc/raasaad-resilience/operator.env
install -o root -g raasaad-resilience-auditor -m 0640 deploy/env/audit.env.example /etc/raasaad-resilience/audit.env
install -o root -g raasaad-resilience-indexer -m 0640 deploy/env/indexer.env.example /etc/raasaad-resilience/indexer.env
install -o root -g raasaad-resilience-pdf -m 0640 deploy/env/pdf-extractor.env.example /etc/raasaad-resilience/pdf-extractor.env
install -o root -g raasaad-resilience-pdf -m 0640 deploy/env/pdf-ocr.env.example /etc/raasaad-resilience/pdf-ocr.env
install -o root -g root -m 0640 deploy/env/library-reconciler.env.example /etc/raasaad-resilience/library-reconciler.env
install -o root -g raasaad-resilience-restorer -m 0640 deploy/env/restore.env.example /etc/raasaad-resilience/restore.env

# Edit all eight files locally. Replace every REPLACE_* value and the example hostname.
# Do not put real secrets in Git, shell history, tickets or CI logs.
editor /etc/raasaad-resilience/worker.env
editor /etc/raasaad-resilience/operator.env
editor /etc/raasaad-resilience/audit.env
editor /etc/raasaad-resilience/indexer.env
editor /etc/raasaad-resilience/restore.env
editor /etc/raasaad-resilience/pdf-extractor.env
editor /etc/raasaad-resilience/pdf-ocr.env
editor /etc/raasaad-resilience/library-reconciler.env

install -o root -g root -m 0644 deploy/systemd/*.service /etc/systemd/system/
install -o root -g root -m 0644 deploy/systemd/*.timer /etc/systemd/system/
systemd-analyze verify /etc/systemd/system/raasaad-resilience-*.service /etc/systemd/system/raasaad-resilience-*.timer
systemctl daemon-reload
```

Check the actual deployment path and working directory before running the commands; if the repository is not at `/opt/raasaad-resilience/current`, change the unit files deliberately and re-run validation. The sample environment files contain placeholders and must never be enabled unchanged.

## Pre-enable validation

- Confirm `stat` shows each environment file as root-owned, mode 0640, and group-readable only by its corresponding service account.
- Confirm the worker and auditor can traverse the object directory, but only the worker can create objects; the auditor must not have write permission. Confirm the indexer can read objects and write only the index directory. Confirm the restorer can read objects and write only to the 0700 restore staging directory.
- Confirm the application tree is not writable by any service identity.
- Run a controlled one-shot worker test against a staging control plane and staging source; verify lease completion and object digest.
- Run the robots refresh with a low limit against staging and confirm required-robots sources remain fail-closed on unavailable responses.
- Run the audit twice: clean store should return 0; a controlled test fixture with a corrupt object should return 2. Never create corruption in production data.
- Run a CDXJ rebuild with a small chunk size on staging; verify record count, output SHA-256, sorted URL keys and preservation of the prior index when a WARC object is corrupt.
- Run a restore drill against a staging WARC object; compare payload SHA-256 with the manifest and verify the resulting bundle is private and outside every document root.
- Verify firewall rules, DNS, TLS, log collection, disk alerts and a restore drill.

Only after all checks pass should an operator enable the timers:

```sh
systemctl enable --now raasaad-resilience-worker.timer
systemctl enable --now raasaad-resilience-robots.timer
systemctl enable --now raasaad-resilience-audit.timer
systemctl enable --now raasaad-resilience-indexer.timer
systemctl list-timers 'raasaad-resilience-*'
```

## Runtime and failure handling

- Worker timer wakes every ~15 seconds; the service handles one lease and exits. Timer activations do not overlap an active oneshot service.
- Robots refresh runs hourly with a maximum batch of 25.
- Object audit runs weekly and is read-only. Exit 2 means anomalies were found; exit 1 means the audit could not execute.
- Review `journalctl -u raasaad-resilience-worker.service`, `journalctl -u raasaad-resilience-robots.service`, `journalctl -u raasaad-resilience-audit.service` and `journalctl -u raasaad-resilience-indexer.service` and `journalctl -u "raasaad-resilience-restore@${OBJECT_SHA256}.service"`. Do not log environment files or tokens.
- Disable timers before maintenance: `systemctl disable --now raasaad-resilience-worker.timer raasaad-resilience-robots.timer raasaad-resilience-audit.timer raasaad-resilience-indexer.timer`.
- Never respond to an audit anomaly by deleting or rewriting objects automatically. Preserve the report and use a separately reviewed recovery procedure.
- The PDF text extractor is invoked per approved file, not by an enabled timer. Install `poppler-utils` and `util-linux` on the isolated host, apply reviewed migrations, then run `systemctl start 'raasaad-resilience-pdf-extractor@FILE_UUID.service'`.
- The library index reconciler is a bounded one-shot command. Apply migration 015 separately, provision a dedicated OpenSearch role with only the required index read/write/delete permissions, and invoke `php bin/reconcile-library-index-once.php` repeatedly until it reports `complete=true`; use an external scheduler for periodic runs. Review its output and monitor failed outbox/purge records.
- The OCR fallback is a separate manual stage. Install `poppler-utils`, `util-linux`, `tesseract-ocr`, `tesseract-ocr-fas` and `tesseract-ocr-eng` (plus any separately reviewed language packs) before invoking `systemctl start 'raasaad-resilience-pdf-ocr@FILE_UUID.service'`. Review the matching journal. Language packs must be preinstalled; the service has no network access and never downloads models. Do not pass unreviewed IDs or upload arbitrary PDFs directly to either service.

The worker and operator units have network access by design. The auditor, indexer and restorer have only AF_UNIX and are not able to open network sockets. The restorer can write only to the private restore staging directory. No public object-serving endpoint is provided by this package.


## cdnjs catalog crawler (metadata only)

The checkpointed catalog crawler is a separate, disabled-by-default unit. It shares the control-plane database; it must not point at a new empty database.

1. Apply migration 016 through the reviewed database migration process before starting the service.
2. Provision a dedicated database identity for `raasaad-resilience-worker`. Grant only the required CDN provider, sync-state, artifact and audit table permissions; do not reuse the operator token or a database superuser.
3. Install and edit `deploy/env/cdn-catalog.env.example` as `/etc/raasaad-resilience/cdn-catalog.env`, root-owned and mode 0640, using the exact same DSN/database as the control-plane API.
4. Explicitly enable the `cdnjs` provider row only after reviewing provider policy. This permits metadata discovery only; redistribution remains pending and no assets are published.
5. Copy `raasaad-resilience-cdn-catalog.service` and `raasaad-resilience-cdn-catalog.timer` into `/etc/systemd/system`, run `systemd-analyze verify`, then reload systemd.
6. Run one bounded staging batch manually and inspect the JSON checkpoint/result and audit rows before enabling the timer.

```sh
php /opt/raasaad-resilience/current/bin/sync-cdnjs-catalog-once.php --limit=2
systemctl enable --now raasaad-resilience-cdn-catalog.timer
systemctl list-timers raasaad-resilience-cdn-catalog.timer
journalctl -u raasaad-resilience-cdn-catalog.service
```

The five-minute timer and batch limit of ten are starting defaults, not a production capacity claim. Tune them only from observed provider/API latency, database load and storage/operations metrics. The crawler only discovers metadata; it never downloads package bytes, approves rights, or serves files. Do not enable it on the production search/crawler host without a separate topology and capacity approval.


## npm replication feed follower (package IDs only)

The npm feed follower is a separate, disabled-by-default worker. It shares the control-plane database with the API and CDN catalog workers.

1. Apply migration 017 using the reviewed migration process.
2. Provision a dedicated database identity with least-privilege access to `resilience_cdn_providers`, `resilience_cdn_provider_sync_state` and `resilience_npm_change_queue`.
3. Install `deploy/env/npm-replication.env.example` as `/etc/raasaad-resilience/npm-replication.env`, root-owned and mode 0640. Set `RESILIENCE_DB_DSN` to the exact same persistent database used by the control-plane API. Do not rely on the per-release SQLite fallback.
4. Explicitly enable the `npm` provider row with a reviewed policy revision. This permits change-feed discovery only.
5. Install `raasaad-resilience-npm-replication.service` and `raasaad-resilience-npm-replication.timer`; run `systemd-analyze verify` and reload systemd.
6. Run a small manual batch in staging and verify the opaque sequence cursor and queue rows before enabling the timer.

```sh
php /opt/raasaad-resilience/current/bin/sync-npm-replication-once.php --limit=100
systemctl enable --now raasaad-resilience-npm-replication.timer
systemctl list-timers raasaad-resilience-npm-replication.timer
journalctl -u raasaad-resilience-npm-replication.service
```

The follower uses the documented `replicate.npmjs.com/registry/_changes` endpoint with `since` and `limit`. It does not use deprecated `include_docs`, attachments, or legacy streaming modes. It queues package identifiers and deletion events only; package metadata and tarball retrieval are separate future stages. No package is automatically approved or published.
\n\n### npm metadata worker\n\nInstall `raasaad-resilience-npm-metadata.service` and `.timer` only after migration 018 is applied to the same persistent database used by the API and npm replication worker. Reuse the reviewed `/etc/raasaad-resilience/npm-replication.env` file. The worker fetches abbreviated package metadata only; it does not download tarballs or publish files.\n\n\n### npm tarball candidate discovery\n\nApply migration 019 to the same persistent database used by the npm replication and metadata workers. Install `raasaad-resilience-npm-candidates.service` and `.timer` only in staging after verifying the shared DSN and enabling the npm provider under a reviewed policy revision. This worker reads local metadata snapshots only; it has no network access and creates review-pending candidate records. It does not download tarballs or publish files.\n

### Operator-gated npm tarball ingestion

This is a manual one-artifact operation, not a timer or bulk mirror. Apply migrations 016–019 through the reviewed migration process to the same persistent database used by the control-plane API and npm metadata workers. Do not use the release-local SQLite fallback. The npm provider must be explicitly enabled, and an operator must approve each artifact after reviewing its license and attribution evidence. The artifact must be in `eligible_pending_ingestion` with `redistribution_status=approved`.

1. Install `deploy/env/npm-ingestion.env.example` as `/etc/raasaad-resilience/npm-ingestion.env`, root-owned and mode 0640. Set the shared database DSN and private roots; never commit secrets.
2. Ensure the dedicated worker identity can write only to the private object and npm quarantine roots and can access the ClamAV socket. Ensure the object root is outside every web document root.
3. Install `raasaad-resilience-npm-ingest@.service`; run `systemd-analyze verify` before daemon reload. Do not enable a timer.
4. Review the artifact ID and rights decision, then run one artifact manually:

```sh
php /opt/raasaad-resilience/current/bin/ingest-npm-tarball-once.php --artifact-id=APPROVED_ARTIFACT_UUID
# Or, after installing the reviewed template:
systemctl start 'raasaad-resilience-npm-ingest@APPROVED_ARTIFACT_UUID.service'
```

The worker streams at most 100 MiB, checks all stored strong SRI digests, validates the tar without extracting or executing package code, binds `package/package.json` to the exact package/version, and requires ClamAV to report clean. Scanner outage is a retryable hard failure; infected or structurally invalid content is quarantined. No public npm endpoint or upstream fallback is enabled by this stage. No production service should be installed or started without separate explicit deployment approval.


### Operator-approved cdnjs ingestion queue

This queue only receives cdnjs artifacts after an operator approves an allowlisted license, evidence URI and attribution. Apply migration 016 through the reviewed process to the same persistent control-plane database; do not use a release-local SQLite fallback. Install `deploy/env/cdn-queue.env.example` as `/etc/raasaad-resilience/cdn-queue.env`, root-owned mode 0640, and set the shared database and private storage paths. Ensure the worker identity has write access only to the object/quarantine roots and access to the ClamAV socket (`SupplementaryGroups=clamav` in the provided unit). Install `raasaad-resilience-cdn-queue.service` and `.timer`, run `systemd-analyze verify`, then validate one approved test artifact in staging before enabling the timer. The timer is not installed or enabled by CI. It processes at most two files per minute, with 10 MiB per-file bounds and five attempts with backoff. Disabling the cdnjs provider pauses claims; rights revocation cancels pending jobs and prevents final publication. npm tarballs are not processed by this generic queue.


### jsDelivr metadata-only discovery

Apply migration 020 to the shared control-plane SQLite database used by npm replication and candidate discovery. Configure /etc/raasaad-resilience/jsdelivr-metadata.env from the example. For the sample SQLite DSN, create /var/lib/raasaad-resilience-control owned by the worker identity (mode 0750); all participating workers must use the exact same database file. Install the jsDelivr service/timer templates and run systemd-analyze verify. Both npm and jsDelivr provider rows must be explicitly enabled before the worker makes requests. The timer is intentionally low-rate (five candidates every ten minutes); the queue has a 5,000-job backpressure limit and metadata snapshots are capped at 1 GiB aggregate. It must remain disabled until staging validates limits, leases, queue behavior and storage. This worker stores only metadata; it never downloads package files or approves redistribution rights.


### Google Fonts explicit family discovery

Apply migration 021 to the same persistent control-plane database used by the CDN review API. Keep the google-fonts provider disabled by default; enable it only for an operator-approved discovery window. Run the one-shot command with explicit family and weights, for example: php bin/discover-google-fonts-once.php --family='Roboto' --weights=400,700 --italic=0 --display=swap. It creates version-pinned WOFF2 candidates with rights still pending; it does not download binaries. There is intentionally no recurring timer until an operator-keyed family catalog or participating-site dependency feed is available. Do not approve a font family until its canonical license and notice evidence has been reviewed.


### Private npm package file extraction

Apply migration 022 to the shared control-plane database. Configure deploy/env/npm-file-extraction.env.example with the same persistent DSN used by npm registry and ingestion workers. Ensure the object store and quarantine directories are private and writable only by the worker identity, and ClamAV is available. Extraction is operator-invoked per exact parent artifact ID; there is no timer. It only creates private file candidates in pending_rights_review. Parent package license approval is not inherited as permission to publish every file. See docs/NPM-PACKAGE-FILE-EXTRACTION.md. No public static-file route is part of this stage.
