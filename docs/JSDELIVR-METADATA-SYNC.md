# jsDelivr metadata synchronization worker

This worker connects the existing npm replication/packument/candidate pipeline to the jsDelivr exact-version metadata adapter. It creates durable metadata-only queue entries for known npm tarball candidates, then stores exact file paths, declared sizes, jsDelivr SHA-256 metadata hashes, default paths and npm JS/CSS entrypoints.

## Data flow

1. npm replication discovers a package identifier.
2. npm packument sync stores bounded package metadata.
3. npm candidate discovery creates exact version/tarball candidates. These remain rights-pending.
4. When both npm and jsDelivr provider rows are explicitly enabled, this worker queues known candidate coordinates and calls the official jsDelivr Data API.
5. The worker stores a normalized metadata snapshot and audit event. It does not change the npm artifact state or rights status.

## Bounds and retry behavior

- One invocation handles at most 20 candidates (default 5).
- Each package version uses at most two API requests: flat file metadata and npm entrypoints.
- The API response cap is 10 MiB; npm file-list metadata is limited to 100 MiB declared package size and 20,000 files by the connector.
- A five-minute lease prevents concurrent duplicate processing. Expired leases can be reclaimed; transient failures use exponential backoff and stop after five attempts.
- The queue applies backpressure at 5,000 pending/processing jobs. Normalized metadata snapshots have a 1 GiB aggregate storage ceiling; reaching it stops new snapshots rather than allowing database growth without bounds.
- API 403/404 responses are marked unsupported and are not retried. Other transport/server failures are retried.
- The supplied timer template runs every ten minutes with a five-package batch, staying far below the provider's sustained 100 requests/minute coordination threshold.
- Both npm and jsDelivr provider flags must be enabled. Both remain disabled by default.

## Installation gate

Apply migration 020 to the same persistent control-plane database used by npm replication and candidate discovery. Configure /etc/raasaad-resilience/jsdelivr-metadata.env from the example with the shared DSN. Install the service/timer templates and run systemd-analyze verify; do not enable the timer until staging verifies the shared DB, queue behavior, provider limits and logs. CI does not install or activate systemd units.

## Rights and publication boundary

This is metadata only. File names, sizes, entrypoints and hashes are not the file bytes and do not establish redistribution permission. The worker never downloads package files, never approves a license, never extracts archives and never publishes to the CDN. Actual bytes must come from the canonical npm tarball, pass upstream SRI and structural validation, require operator-approved rights, pass fail-closed malware scanning and be stored privately before any public route can serve them.
