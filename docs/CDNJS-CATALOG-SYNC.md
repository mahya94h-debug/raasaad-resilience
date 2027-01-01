# cdnjs full-catalog synchronization

## Discovery contract

The connector uses the official `GET https://api.cdnjs.com/libraries?fields=name` browse endpoint. The published cdnjs API documents this as browsing all libraries; it does not document offset/page-number pagination. RaaSaaD therefore does not invent an `offset` parameter or depend on undocumented Algolia internals.

The complete response is fetched through the existing DNS-pinned HTTPS fetcher with a 10 MiB hard response ceiling. The connector validates every library identifier, deduplicates names, sorts them bytewise and requires the API's `total` and `available` counts to agree with the returned complete list. A truncated or inconsistent response fails closed and cannot advance the checkpoint.

## Resumable traversal

`CdnjsCatalogSyncService::syncCatalogBatch()` processes a bounded number of names from the sorted snapshot. After each library's exact-version metadata and file manifests have been committed, it stores the last successful library name in `resilience_cdn_provider_sync_state.cursor`.

- A process interruption resumes strictly after the last committed library.
- A failure leaves the checkpoint at the last successful library and records a stable error code.
- Replayed libraries are idempotent through the unique artifact coordinate and update `last_seen_upstream_at`.
- At the end of a complete sweep, the cursor is cleared and `last_success_at` is advanced. The next scheduled sweep starts from the beginning, discovering additions and refreshing existing metadata.
- If a new library is added lexicographically before the current cursor during a sweep, it is picked up on the next full sweep. No item is permanently skipped.
- A corrupt checkpoint is an operator-visible failure; the worker does not silently reset it.

The provider must be explicitly enabled in the provider registry before the scheduled sync can make upstream requests. This switch permits metadata discovery only; it does not approve redistribution or make any artifact public. Every discovered artifact remains `redistribution_status=pending` and `state=discovered` until the independent rights-review and ingestion pipeline approves it.

## Runtime

One-shot command:

```sh
php bin/sync-cdnjs-catalog-once.php --limit=10
```

The systemd service/timer templates run one bounded batch every five minutes. Install the environment file with root ownership and mode 0640, point it to the exact same database used by the control-plane API, and grant the worker a dedicated least-privilege DB identity. Apply migration 016 separately before enabling the timer. Do not let the worker create a separate SQLite database or run schema migrations.

A batch is capped at 10 libraries. Each library synchronization currently inspects up to three exact versions and enforces the existing per-library file-manifest ceiling. The batch size and schedule are deliberately conservative; tune only after observing API response times, database write load and provider rate guidance.

## Operational gates

- This code does not download artifact bytes. It discovers catalog metadata only.
- It does not enable the provider, approve licenses, or change any artifact to `available_verified`.
- It does not create public serving paths or fall back to upstream origins.
- The timer template is not installed or enabled by CI. Staging validation, DB grants, migration state, API rate behaviour and an outage drill are required before any operational activation.
- cdnjs maintainers state that mirror operators can request read-only S3 credentials to their Cloudflare R2 bucket for faster syncing. Requesting credentials requires a separate maintainer interaction and is not automated by this repository.

## Next stages

1. Add provider-specific license evidence and attribution capture before rights review.
2. Build an observed-dependency prioritizer so legacy versions used by participating Iranian sites outrank arbitrary old versions.
3. Add a separate, bounded artifact-ingestion queue with provider-specific quotas and retry/backoff.
4. Implement npm registry replication only after validating its current replication contract, then jsDelivr metadata discovery and Google Fonts family/license handling.
5. Measure catalog, eligible-artifact and observed-site dependency coverage with explicit denominators; never publish an invented percentage.
