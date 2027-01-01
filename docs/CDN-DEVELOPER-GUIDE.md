# RaaSaaD CDN — developer guide

Status: cdnjs and jsDelivr npm static-asset delivery plus npm-compatible read-only registry routes are implemented in the repository. They are not production-live until DNS, TLS, Nginx routing, artifact availability, capacity and outage tests are completed.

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

<!-- jsDelivr npm asset: exact version and file -->
<script src="https://cdn.raasaad.ir/jsdelivr/npm/bootstrap@5.3.3/dist/js/bootstrap.min.js"></script>


For npm projects, set the registry in `.npmrc` and install an exact version:

```ini
registry=https://cdn.raasaad.ir/npm/
```

```

Always copy the exact URL and SRI value from the live RaaSaaD catalog. The examples above must not be copied as-is unless those exact artifacts appear as verified in the catalog.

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

The cdnjs URL route is implemented in the control plane for the dedicated host `cdn.raasaad.ir`: `/cdnjs/<library>/<exact-version>/<file>`. The jsDelivr npm asset route is `/jsdelivr/npm/<encoded-package>@<exact-version>/<file>`, including scoped package support. Both serve only entries in `available_verified` with approved redistribution rights, an enabled provider and a matching content-addressed object key. Responses include ETag, bounded cache lifetime, CORS, cross-origin resource policy and `nosniff`. The body is handed to Nginx through an internal-only `X-Accel-Redirect`; the object directory must never be directly web-accessible.

This is code in the repository, not a live service. DNS, TLS, a dedicated CDN virtual host, the Nginx internal-location include, object-store path alignment, load/range tests and production approval are still required. The npm-compatible read-only registry surface is implemented in code at `https://cdn.raasaad.ir/npm/`: abbreviated packuments and exact tarballs are served only for locally stored, rights-approved, verified versions. Configure npm with `registry=https://cdn.raasaad.ir/npm/`; use the [privacy-preserving lockfile migration tool](NPM-LOCKFILE-MIGRATION.md) to check exact local coverage and create a reviewed lockfile copy.


## Live portal and catalog API

The planned developer portal path is `https://cdn.raasaad.ir/guide/`. The read API is `GET /v1/cdn/search?q=<term>&provider=<cdnjs|jsdelivr|npm>&limit=50`, `GET /v1/cdn/status` and `POST /v1/cdn/npm/availability`. Search results contain only artifacts marked `available_verified` with approved redistribution rights and enabled providers. Provider-specific URLs are generated for cdnjs, jsDelivr npm files and npm tarballs. The status endpoint reports measured counts and bytes; it intentionally returns no coverage percentage until a denominator from observed site dependencies is available.

The portal and API are committed to the repository but are not public until the CDN DNS, TLS and virtual host are provisioned and the deployment is explicitly approved.


## Portability and rollback

Using RaaSaaD is optional. Keep the original package manifest and lockfile, pin exact versions and retain integrity checks. Do not remove the original provider configuration until the replacement has been tested. The migration and rollback guarantees are defined in [Portability and exit guarantees](PORTABILITY-AND-EXIT.md). The npm-compatible registry read endpoint is implemented in the repository but is not live until DNS, TLS, Nginx routing, object storage, dependency completeness and outage tests are completed. Do not configure production package managers against it before those release gates pass. Portable export and independent mirror synchronization remain pending.
