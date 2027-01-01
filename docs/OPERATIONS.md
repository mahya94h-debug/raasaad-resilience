# Operations

## Current state

An internal PHP control-plane prototype exists with operator-gated source registration, capture leases, a pinned HTTPS fetcher, a one-shot capture worker, WARC response records, strict WARC verification, private content-addressed storage, a read-only integrity audit, a bounded-memory rebuildable CDXJ index and a private single-object restore drill. It also includes a bounded robots policy refresh command. No worker or scheduler is installed in production; there is no customer portal, safe archive-serving path, retention/deletion workflow, full restore service or production deployment; a private single-object restore drill is available. The prototype must remain private.

## Local verification

See [Control-plane development](CONTROL-PLANE.md). CI runs the PHP 8.3 control-plane integration tests and Python API-contract tests.

## Before any staging deployment

1. Select an isolated host and storage backend; do not reuse the RaaSaaD search host as the only copy.
2. Validate the selected production database driver and schema migrations.
3. Establish separate staging credentials and managed secrets.
4. Put the API behind a private network boundary and TLS; restrict worker egress.
5. Establish monitoring for queue age, capture failures, storage capacity, replication lag, integrity failures and restore outcomes.
6. Set quotas and operator pause/kill switches.
7. Test backup, deletion, key rotation and full restore.
8. Document rollback and incident contacts.

## Offline readiness

Maintain signed deployment artifacts, OS/package repositories or pinned dependencies, container images, database migration bundles, configuration templates and recovery instructions in an independently accessible location. Test a complete restore with external network access disabled.

## Release gate

A release must have passing CI, reviewed migrations, documented rollback, security review for exposed endpoints, verified artifact checksums and a successful restore test appropriate to the service.


## Capture worker

Run one lease at a time with `php bin/worker-once.php` under a dedicated unprivileged worker account. Set `RESILIENCE_CONTROL_PLANE_URL`, `RESILIENCE_WORKER_TOKEN` and `RESILIENCE_OBJECT_STORE_ROOT` through a root-owned environment file with restrictive permissions. The object-store root must be outside every web document root and accessible only to the worker/service identities that require it.

A supervisor may restart the one-shot process after it exits. Configure bounded restart rate, memory/CPU limits, a read-only application tree, writable access only to the object store and required temporary paths, and firewall egress limited to the control plane plus public TCP/443. Do not expose the control-plane API or object-store directory publicly. No systemd unit or production deployment is included by this change.


## Object-store integrity audit

Run `php bin/audit-object-store.php` with `RESILIENCE_OBJECT_STORE_ROOT` set to the private object-store directory. The command performs a read-only scan of digest-sharded objects, verifies each file's SHA-256 against its object name, and reports unexpected entries. Exit code 0 means no corruption or unexpected entries; exit code 2 means the scan completed but found anomalies; exit code 1 means the audit could not run. It never deletes or repairs data. Preserve the report and investigate/quarantine anomalies through a separately reviewed recovery procedure.


## Robots policy refresh

Run `php bin/refresh-robots.php --limit=25` under the private control-plane identity with database settings and a dedicated `RESILIENCE_OPERATOR_TOKEN`. Successful 2xx/404/410 results are refreshed after 24 hours; unavailable responses retry after one hour and keep required-robots sources paused for new claims. Schedule the command with an external timer only after setting up monitoring for its JSON counters and failures. Do not reuse the worker or service token as the operator credential.


## Hardened systemd runtime package

The repository includes reviewed systemd templates for the one-shot capture worker, robots refresh and read-only object-store audit. They are deployment templates, not an installer and not evidence that any service is running. See [the deployment guide](../deploy/README.md).

The templates use separate non-login identities for worker, operator and auditor. The worker can write only to the private object-store directory; the auditor receives read access through a dedicated group and runs with no network address families; the operator has its own environment file and database/operator credentials. Secrets must be provisioned locally and must never be committed.

Before enabling timers, verify the control-plane endpoint, database permissions, object-store capacity, TLS trust, host firewall policy, alerting and rollback plan. The worker's systemd network-family restriction is not an egress destination allowlist: host firewall policy must independently permit DNS and the required HTTPS destinations while denying private, loopback, link-local and other prohibited destinations. SafeHttpFetcher performs address validation and IP pinning for capture requests, but does not replace host egress controls.

Do not enable these units on the existing RaaSaaD search/crawler host without a separate capacity, isolation and security review. In particular, do not point the object store at a web document root or reuse production search/crawler credentials.


## WARC verification and CDXJ index

Run `php bin/rebuild-cdxj.php --chunk-size=5000` with `RESILIENCE_OBJECT_STORE_ROOT` and `RESILIENCE_CDXJ_INDEX_PATH` set. The command verifies the object SHA-256, WARC record framing, HTTP body length, WARC block digest and payload digest before adding an entry. It uses bounded sorted chunks and a k-way merge, then atomically publishes the index. Any invalid or unexpected object aborts the rebuild and preserves the previous index. See [CDXJ format and operations](CDXJ.md).

The index is private metadata, not a public serving endpoint. It must remain outside the object store and all document roots. The indexer runs without network access and has write access only to the index directory.


## Private WARC restore drill

Use `php bin/restore-warc.php <object-sha256>` with `RESILIENCE_OBJECT_STORE_ROOT` and `RESILIENCE_RESTORE_STAGING_ROOT` configured. The command verifies the stored WARC record and atomically writes a private `payload.bin` plus `manifest.json` bundle to a random staging directory. The supplied systemd template mounts objects read-only, restricts the restorer to the staging directory and has no network access. This extracts a response payload; it is not a full website restore, HTTP replay or permission to serve the recovered bytes. See [RESTORE.md](RESTORE.md).
