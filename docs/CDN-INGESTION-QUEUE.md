# cdnjs and jsDelivr approved-artifact ingestion queue

The queue is deliberately separate from catalog discovery and rights review. A library or package file can be discovered without being downloaded, and an artifact cannot enter this queue until an operator approves redistribution with an allowlisted license, HTTPS evidence URI and attribution text.

## State flow

`discovered/pending` → operator approval → `eligible_pending_ingestion/approved` + one pending job in the same database transaction → leased worker → `available_verified` + job `done`.

Denial/revocation never queues a download. Pending jobs whose artifact rights are no longer eligible are cancelled before a claim. A provider must also be enabled; disabling a provider pauses claims for that provider. npm tarballs are intentionally excluded from this generic queue and continue through the separate streaming/manifest/SRI/ClamAV ingestion path.

## Lease and retry contract

- One job is claimed per worker iteration with a random 256-bit lease token and a five-minute lease.
- Active leases cannot be claimed by another worker. Expired leases can be reclaimed with an incremented attempt count.
- Completion and failure require the current lease token; stale workers cannot overwrite a newer claim.
- Transient failures return to `pending` with exponential backoff; the default maximum is five attempts. Exhausted jobs become `failed`.
- If rights are withdrawn or the artifact leaves the eligible state during work, failure handling cancels the job rather than retrying it.
- Error details are not copied into public responses; the database stores stable error codes and the worker logs diagnostic text.
- The artifact ingestion service rechecks provider enablement, policy revision, source URI, exact package coordinates, license/evidence/attribution and upstream SRI metadata inside the final publication transaction. It also verifies the private object digest before publishing.

## Bounded runtime

One-shot command:

```sh
php bin/ingest-cdn-queue-once.php --limit=2
```

The systemd timer template runs at most two artifacts per minute. Each artifact is capped at 10 MiB, and the worker uses the existing SSRF-safe HTTPS fetcher, content-type allowlist, upstream SRI checks, fail-closed ClamAV scan and private SHA-256 object store. The timer is a template only; CI does not install or enable it.

Install the environment file root-owned mode 0640, point it to the same persistent database used by the control plane, ensure the worker can write to the shared `/var/lib/raasaad-resilience-control` database directory and only the required private object/quarantine roots, and grant access to the ClamAV socket. Apply migration 016 through the reviewed migration process before installing the timer. The object root must not be web-readable; delivery must use the Nginx internal redirect.

## Limits and next controls

This queue supports cdnjs and jsDelivr static assets. npm tarballs remain on their separate streaming/manifest validation path. It does not automatically approve catalog entries, bulk mirror every file, ingest every npm package, implement per-provider bandwidth/storage quotas, purge edge caches, or guarantee a complete dependency graph. A production rollout still requires staging validation, disk/bandwidth quotas, monitoring, rate-policy review, rights-revocation drills and an outage simulation. Keep provider disabled until those gates are explicitly approved.
