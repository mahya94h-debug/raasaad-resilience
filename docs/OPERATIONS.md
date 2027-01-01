# Operations

## Current state

An internal PHP control-plane prototype exists. It can register sources in a pending-review state and enqueue idempotent capture requests after operator approval. There is no capture worker, object storage, customer portal, backup/restore service or production deployment. The prototype must remain private.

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
