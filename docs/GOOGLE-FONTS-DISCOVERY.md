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

The connector is connected to durable family snapshots and version-pinned WOFF2 candidates. An operator can explicitly discover a family after applying migration 021 and enabling the Google Fonts provider:

```sh
php bin/discover-google-fonts-once.php --family='Roboto' --weights=400,700 --italic=0 --display=swap
```

Each discovered file remains pending rights review. After an operator approves its canonical family license and attribution, the shared CDN ingestion worker downloads the exact fonts.gstatic.com file, checks MIME and content, scans it fail-closed, stores it privately by digest and marks it verified. The code includes a local binary route such as `https://cdn.raasaad.ir/fonts/google/Roboto/v30/Roboto-Regular.woff2` and a generated stylesheet route `https://cdn.raasaad.ir/fonts/google/Roboto/{css_sha256}.css`. The stylesheet route emits only local WOFF2 URLs and returns 503 until every face in that exact CSS snapshot is approved, verified and present. The public family availability endpoint is `GET https://cdn.raasaad.ir/v1/cdn/fonts/google/availability?family=Roboto`; it returns up to ten latest CSS2 snapshots, per-face local availability and a `stylesheetUrl` only when every exact face is approved, verified and present. It never exposes upstream font URLs or private object paths. DNS/TLS/Nginx and production storage are still release gates. The provider remains disabled by default and no origin fallback is created. The current ingestion path enforces the exact gstatic host, WOFF2 MIME and wOF2 signature, fail-closed scanning, rights revalidation and private content-addressed storage before delivery. Production DNS/TLS/Nginx rollout remains pending.

## References

- CSS2 API syntax and request model: https://developers.google.com/fonts/docs/css2
- Google Fonts Developer API and API-key requirement: https://developers.google.com/fonts/docs/developer_api
- Google Fonts metadata and license field definitions: https://googlefonts.github.io/gf-guide/metadata.html
