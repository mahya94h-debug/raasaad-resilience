# Offline website CDN dependency audit

This tool inventories recognized external CDN URLs in a local website build before migration to RaaSaaD. It is intentionally offline: it reads local static files only, makes zero network requests, sends no site data to RaaSaaD and never edits the site.

## Run

~~~sh
php bin/audit-site-cdn-dependencies.php ./dist
php bin/audit-site-cdn-dependencies.php ./dist --json
php bin/audit-site-cdn-dependencies.php ./dist --json --output=./cdn-audit-report.json
~~~

The output file is created with mode 0600. Keep it private if it contains internal file paths or deployment details.

## What it scans

- HTML, CSS, JavaScript (including module files), JSON/source maps, XML, SVG and text files.
- src, dist or another directory you explicitly pass.
- It skips .git, .svn, .hg, node_modules, .cache, .next, .nuxt and symlinks.
- Limits: 50,000 files, 2 MiB per file, 100 MiB total scanned bytes, and 32 path segments per dependency.

## Recognized sources

- cdnjs exact /ajax/libs/{library}/{version}/{file} paths.
- jsDelivr npm exact /npm/{package}@{version}/{file} paths.
- unpkg exact npm {package}@{version}/{file} paths.
- Google Fonts CSS2 family URLs and direct fonts.gstatic.com font URLs.

GitHub CDN routes, dynamic runtime URL construction, CSS/JS dependency graphs, inline data URLs, and URLs assembled from variables are not fully resolved. The report is an inventory of URLs visible in static text, not a proof of complete dependency closure. It also builds an approximate local reachability graph from HTML entrypoints through relative HTML/CSS/JavaScript imports. Each external dependency is annotated with reachable and unreachable reference counts. Computed imports, runtime URL construction, missing local assets and dynamic imports keep closureComplete=false; do not treat a true static result as proof against server-side or runtime dependencies.

## Reading the report

- candidate_not_verified: a deterministic RaaSaaD candidate URL was constructed. This is not a claim that the artifact is mirrored or approved.
- requires_availability_check: query the exact Google Fonts family availability endpoint; use only a non-null stylesheetUrl where every face is complete.
- needs_google_fonts_context: a direct WOFF2 URL lacks the family/style context needed to select a complete local stylesheet.
- unpinned_version / unpinned_or_implicit_entrypoint: pin an exact version and explicit file path first.
- unsupported_* / unsafe_coordinate: manual review is required.

For npm static files, submit the exact package, version and path coordinates to POST /v1/cdn/npm/files/availability. Use a returned URL and SRI only when available=true. For cdnjs, submit the exact provider/package/version/path coordinates to POST /v1/cdn/availability. Use a returned URL and SRI only when available=true. Candidate mappings never bypass rights review. If the exact version is not yet in the discovered catalog, an operator can run `php bin/sync-cdnjs-version-once.php --library=jquery --version=1.12.4`. This reads the official cdnjs catalog and creates pending metadata candidates only; it does not download binaries or approve redistribution.

## Portability and safety

Generate a provider-specific availability plan from the audit report:

~~~sh
php bin/build-cdn-migration-plan.php ./cdn-audit-report.json --output=./cdn-migration-plan.json
~~~

The plan deduplicates exact cdnjs and npm file coordinates into bounded POST request bodies and lists Google Fonts family checks separately. It is still offline and does not submit requests. Review the report and plan, submit them to the documented availability APIs, then use only confirmed available URLs and SRI values.

The command does not rewrite HTML, CSS, JavaScript, lockfiles or build configuration. It does not install an SDK, create an account, contact RaaSaaD, upload a dependency list or modify the source directory. Developers choose which exact dependencies to migrate and can keep their own origin or another independent mirror as a fallback.
