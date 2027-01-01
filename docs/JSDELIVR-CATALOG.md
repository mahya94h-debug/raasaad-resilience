# jsDelivr npm static-asset mirror

This adapter uses the official jsDelivr Data API to discover exact npm package versions, file trees and JS/CSS entrypoints. It is an asset-discovery adapter, not an unrestricted web crawler. Official API documentation: [jsDelivr Data API](https://www.jsdelivr.com/docs/data.jsdelivr.com) and [API source/specification](https://github.com/jsdelivr/data.jsdelivr.com).

## Discovery contract

- Input is an exact npm package name already present in the RaaSaaD npm metadata snapshot.
- The connector verifies package/version coordinates against `data.jsdelivr.com`, reads the recursive package file manifest and entrypoints, and accepts only SHA-256 file hashes from the official API.
- Default bounds are at most three exact versions, 50 selected files per version, 10 MiB per file at ingestion, 20,000 tree nodes, 32 directory levels and 10 MiB of API metadata per response.
- Only browser/static extensions are considered: JS/MJS/CJS, CSS, common web fonts, PNG/JPEG/GIF/WebP/AVIF, WASM, source maps and JSON. README, package scripts, binaries and arbitrary files are not mirrored.
- Entry points and the package default file are prioritized; other selected files follow. The API's SHA-256 value is recorded as SRI and verified again against downloaded bytes during ingestion.
- Scoped package coordinates are preserved. Source downloads are exact `https://cdn.jsdelivr.net/npm/...` paths validated against the provider allowlist.
- The connector identifies itself in the API User-Agent and does not use high-rate polling. jsDelivr documents a 150 MB npm package-listing limit and asks sustained users above 100 requests/minute to contact the maintainers.

## Rights and ingestion

Discovery creates `discovered` / `pending` rows only. A package's `license` field is metadata, not permission to redistribute. An operator must approve an allowlisted license, HTTPS evidence URI and attribution. Approval atomically queues the artifact; the shared CDN worker then uses pinned HTTPS fetch, content-type validation, SRI verification, fail-closed ClamAV and private SHA-256 storage. Any upstream hash/source change for the same immutable version quarantines the candidate instead of silently replacing it.

Explicit one-package sync:

```sh
php bin/sync-jsdelivr-package-once.php --package=bootstrap --max-versions=3 --max-files=50
```

The jsDelivr provider is disabled by default. This command requires a verified npm metadata snapshot and an enabled provider policy. It does not scan every npm package automatically. Start with packages observed in participating sites or an operator-curated priority list.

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

- jsDelivr GitHub (`/gh/`) package discovery and delivery.
- Automatic priority selection from measured Iranian site dependencies.
- Full npm package file mirroring, files above the 10 MiB per-file ingestion limit, and packages that exceed jsDelivr's file-list API limits.
- Automatic license approval, public production deployment, DNS/TLS provisioning, edge purge propagation, multi-node replication and dependency-closure guarantees.

The repository routes are implemented but are not production-live until the provider policy, DNS/TLS, Nginx internal-object location, storage quotas, staging tests and outage simulation are approved.
