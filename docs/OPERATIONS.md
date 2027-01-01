# Operations

## Current state

Foundation repository only. No production service, endpoint, storage bucket, backup agent or user-facing portal is deployed yet.

## Before any staging deployment

1. Select an isolated host and storage backend; do not reuse the RaaSaaD search host as the only copy.
2. Establish separate staging credentials and managed secrets.
3. Configure monitoring for queue age, capture failures, storage capacity, replication lag, integrity failures and restore outcomes.
4. Set quotas and operator pause/kill switches.
5. Test backup, deletion, key rotation and full restore.
6. Document rollback and incident contacts.

## Offline readiness

Maintain signed deployment artifacts, OS/package repositories or pinned dependencies, container images, database migration bundles, configuration templates and recovery instructions in an independently accessible location. Test a complete restore with external network access disabled.

## Release gate

A release must have passing CI, reviewed migrations, documented rollback, security review for exposed endpoints, verified artifact checksums and a successful restore test appropriate to the service.
