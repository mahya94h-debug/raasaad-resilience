# RaaSaaD CDN — developer guide

Status: cdnjs delivery and npm-compatible read-only registry routes are implemented in the repository. They are not production-live until DNS, TLS, Nginx routing, artifact availability, capacity and outage tests are completed.

## Why use the RaaSaaD mirror?

The mirror is intended to keep approved, version-pinned front-end dependencies available from domestic infrastructure during international connectivity disruptions. Only artifacts marked **Available and Verified** in the RaaSaaD catalog should be treated as locally mirrored.

## URL examples

The following examples describe the implemented route shapes. They are not a claim that the service is live:

```ini
# .npmrc
registry=https://cdn.raasaad.ir/npm/
```

```html
<!-- cdnjs library: exact version and file -->
<link rel="stylesheet"
      href="https://cdn.raasaad.ir/cdnjs/bootstrap/5.3.3/css/bootstrap.min.css">
```

Always copy the exact URL and SRI value from the live RaaSaaD catalog. The examples above must not be copied as-is unless those exact artifacts appear as verified in the catalog.

## Google Fonts WOFF2 files

After a family has been discovered, its license reviewed, and each binary ingested and verified, the local WOFF2 route is:

```css
@font-face {
  font-family: 'Roboto';
  font-style: normal;
  font-weight: 400;
  font-display: swap;
  src: url('https://cdn.raasaad.ir/fonts/google/Roboto/v30/Roboto-Regular.woff2') format('woff2');
}
```

This binary route is implemented in the repository but is not production-live until the CDN host, TLS, Nginx internal object location and verified local objects are deployed. There is not yet a local CSS2 stylesheet generator; do not point sites at this route until the asset status API confirms the file is available.

## Production integration rules

- Pin exact versions. Do not use `latest`, `@3`, semver ranges, mutable tags or unversioned paths.
- Preserve or update `integrity` and `crossorigin` attributes using the SRI generated for the mirrored bytes.
- Do not assume a package's root URL is a valid browser entry point; select a concrete file listed in its manifest.
- For ESM imports, use only documented immutable file URLs and validate transitive imports. A single mirrored entry file does not guarantee its dependency graph is mirrored.
- Self-host CSS-referenced fonts and images as well; changing only the stylesheet URL may leave external dependencies.
- Test the site with international egress disabled before declaring it outage-ready.
- Keep a fallback plan under the site's own control; RaaSaaD availability does not replace application-level resilience.

## Migration workflow

1. Inventory all external scripts, stylesheets, fonts, ESM imports, CSS `url()` references and runtime-loaded assets.
2. Resolve each dependency to provider, package, exact version and file path.
3. Check RaaSaaD catalog state, license and integrity.
4. Replace only dependencies marked Available and Verified.
5. Update SRI hashes and any CSP allowlists.
6. Scan CSS and transitive module references for remaining external origins.
7. Run browser tests and an egress-blocked integration test.
8. Monitor RaaSaaD status and review catalog freshness.

## Availability and status

The eventual catalog API will distinguish at least `discovered`, `eligible_pending_ingestion`, `available_verified`, `quarantined`, `denied_rights`, `stale` and `withdrawn`. Only `available_verified` is eligible for public delivery.

## Important limitation

A mirror cannot automatically replace external URLs already embedded in other websites. Each site must migrate its references (manually, through its build system, or through an explicitly supported integration) before an outage. RaaSaaD will provide copy-ready snippets and migration guidance; it will not silently rewrite arbitrary sites or proxy unknown requests.


## Current implementation status

The cdnjs URL route is implemented in the control plane for the dedicated host `cdn.raasaad.ir`: `/cdnjs/<library>/<exact-version>/<file>`. It only serves entries in `available_verified` with approved redistribution rights and a matching content-addressed object key. Responses include ETag, bounded cache lifetime, CORS, cross-origin resource policy and `nosniff`. The body is handed to Nginx through an internal-only `X-Accel-Redirect`; the object directory must never be directly web-accessible.

This is code in the repository, not a live service. DNS, TLS, a dedicated CDN virtual host, the Nginx internal-location include, object-store path alignment, load/range tests and production approval are still required. The npm-compatible read-only registry surface is now implemented in code at `https://cdn.raasaad.ir/npm/`: abbreviated packuments and exact tarballs are served only for locally stored, rights-approved, verified versions. Configure npm with `registry=https://cdn.raasaad.ir/npm/`; existing lockfiles still require a deliberate, reviewed `resolved` URL migration. See [npm local registry guide](NPM-LOCAL-REGISTRY.md).


## Live portal and catalog API

The planned developer portal path is `https://cdn.raasaad.ir/guide/`. The initial read API is `GET /v1/cdn/search?q=<term>&provider=cdnjs&limit=50` and `GET /v1/cdn/status`. Search results contain only artifacts marked `available_verified` with approved redistribution rights. The status endpoint reports measured counts and bytes; it intentionally returns no coverage percentage until a denominator from observed site dependencies is available.

The portal and API are committed to the repository but are not public until the CDN DNS, TLS and virtual host are provisioned and the deployment is explicitly approved.


## Portability and rollback

Using RaaSaaD is optional. Keep the original package manifest and lockfile, pin exact versions and retain integrity checks. Do not remove the original provider configuration until the replacement has been tested. The migration and rollback guarantees are defined in [Portability and exit guarantees](PORTABILITY-AND-EXIT.md). The npm-compatible registry read endpoint is implemented in the repository but is not live until DNS, TLS, Nginx routing, object storage, dependency completeness and outage tests are completed. Do not configure production package managers against it before those release gates pass. Portable export and independent mirror synchronization remain pending.
