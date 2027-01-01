# Google Fonts CSS2 metadata discovery

RaaSaaD now has a bounded connector for explicit Google Fonts CSS2 requests. It accepts a family name, selected static weights, optional italic variants and a font-display value. It requests the official CSS2 endpoint, parses the returned font-face declarations, and extracts only WOFF2 URLs hosted on the exact fonts.gstatic.com host.

## Supported scope

- Exact family names and selected weights from 100 through 900.
- Optional italic faces.
- CSS2 display values: auto, block, swap, fallback and optional.
- Up to 256 font-face blocks and 2 MiB of CSS per request.
- Each face must resolve to one HTTPS WOFF2 URL on fonts.gstatic.com, with a safe path and no query, fragment, credentials or alternate host.
- The CSS request uses DNS-pinned HTTPS and a project-identifying modern browser User-Agent so Google returns WOFF2-compatible CSS.

The connector returns normalized family/style/weight/display/unicode-range descriptors, font URLs, CSS byte count and CSS SHA-256. It does not fetch the font binaries or serve rewritten CSS.

## Catalog limitation

The Google Fonts Developer API can enumerate and sort the full family catalog, but it requires a Google API key. RaaSaaD does not contain a key and does not scrape the public website as a substitute. The CSS2 endpoint supports explicit family requests without turning this connector into an unbounded global crawler. A future catalog connector must use an operator-provided secret stored outside Git, apply a low-rate checkpointed sync and retain a reproducible catalog snapshot.

## Rights and safety

CSS2 responses do not prove redistribution rights. Google Fonts families can carry different licenses; each family and its included notices must be reviewed against the canonical Google Fonts metadata/repository evidence before binary ingestion. A public stylesheet URL is not permission to mirror its files.

The connector is now connected to a durable family snapshot and rights-pending asset-candidate service. An operator can explicitly discover a family after enabling the Google Fonts provider:

```sh
php bin/discover-google-fonts-once.php --family='Roboto' --weights=400,700 --italic=0 --display=swap
```

Apply migration 021 first. The command records CSS metadata and creates version-pinned WOFF2 candidates with redistribution status pending. No WOFF2 bytes are downloaded, no license is auto-approved, no file is placed in the public CDN catalog and no origin fallback is created. The provider remains disabled by default. Future font ingestion must use the exact gstatic URL, verify the downloaded bytes and MIME/magic, scan in quarantine, preserve attribution/license notices, and serve only after operator approval and private content-addressed storage.

## References

- CSS2 API syntax and request model: https://developers.google.com/fonts/docs/css2
- Google Fonts Developer API and API-key requirement: https://developers.google.com/fonts/docs/developer_api
- Google Fonts metadata and license field definitions: https://googlefonts.github.io/gf-guide/metadata.html
