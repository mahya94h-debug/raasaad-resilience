# jsDelivr npm static-asset mirror

This catalog sync consumes the repository's durable jsDelivr metadata snapshots, populated by the official `JsDelivrDataConnector` and `JsDelivrMetadataSyncService`. The connector validates exact npm package versions, flat file manifests, SHA-256 digests and JS/CSS entrypoints; it also supports GitHub metadata discovery. This stage turns already-fetched metadata into rights-pending static-file candidates. Official API documentation: [jsDelivr Data API](https://www.jsdelivr.com/docs/data.jsdelivr.com) and [API source/specification](https://github.com/jsdelivr/data.jsdelivr.com).

## Discovery contract

- Input is an exact npm package name with a verified npm packument snapshot and corresponding jsDelivr metadata snapshots in the shared control-plane database.
- No additional provider request is made by this catalog-candidate step; it consumes the durable metadata worker's stored exact-version manifest.
- Default bounds are at most three exact versions, 50 selected files per version, 10 MiB per file at ingestion, 20,000 manifest entries and 100 MiB per package metadata snapshot.
- Only browser/static extensions are considered: JS/MJS/CJS, CSS, common web fonts, PNG/JPEG/GIF/WebP/AVIF, WASM, source maps and JSON. README, package scripts, binaries and arbitrary files are not mirrored.
- Entry points and the package default file are prioritized; other selected files follow.
- Scoped package coordinates are preserved. Source downloads are exact `https://cdn.jsdelivr.net/npm/...` paths validated against the provider allowlist.

## Rights and ingestion

Discovery creates `discovered` / `pending` rows only. A package's `license` field is metadata, not permission to redistribute. An operator must approve an allowlisted license, HTTPS evidence URI and attribution. Approval atomically queues the artifact; the shared CDN worker then uses pinned HTTPS fetch, content-type validation, SRI verification, fail-closed ClamAV and private SHA-256 storage. Any upstream hash/source change for the same immutable version quarantines the candidate instead of silently replacing it.

Explicit local candidate sync:

```sh
php bin/sync-jsdelivr-package-once.php --package=bootstrap --max-versions=3 --max-files=50
```

This command reads the durable jsDelivr metadata snapshots only; it performs no network request. The jsDelivr metadata worker must first fetch the exact-version manifest, and both npm and jsDelivr provider policies must be enabled for that worker. The catalog candidate step does not crawl every npm package automatically. Start with packages observed in participating sites or an operator-curated priority list.

## Local delivery

A verified file is delivered from:

```text
https://cdn.raasaad.ir/jsdelivr/npm/<encoded-package>@<exact-version>/<package-relative-file>
```

Example migration:

```html
<!-- upstream -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.min.js"></script>

<!-- local, only after the exact file is verified and available -->
<script src="https://cdn.raasaad.ir/jsdelivr/npm/bootstrap@5.3.3/dist/js/bootstrap.min.js"></script>
```

Scoped packages use a percent-encoded package separator, for example `%40scope%2Fpackage`. Delivery is restricted to `cdn.raasaad.ir`, requires the provider to be enabled, and serves only exact approved local objects. Missing objects return an error; no jsDelivr origin fallback or arbitrary proxy exists. ETag, Range, CORS and bounded cache headers are provided.

## Not covered

- Local jsDelivr GitHub (`/gh/`) delivery, despite metadata discovery support in the official connector.
- Automatic priority selection from measured Iranian site dependencies.
- Full npm package file mirroring, files above the 10 MiB per-file ingestion limit, and packages that exceed jsDelivr's metadata API limits.
- Automatic license approval, public production deployment, DNS/TLS provisioning, edge purge propagation, multi-node replication and dependency-closure guarantees.

The repository routes are implemented but are not production-live until the provider policy, DNS/TLS, Nginx internal-object location, storage quotas, staging tests and outage simulation are approved.
