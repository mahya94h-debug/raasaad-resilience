# npm private package file extraction

This operator-invoked stage extracts static web assets from an already ingested, locally verified npm tarball. It is intentionally separate from npm replication, metadata discovery, tarball ingestion and public registry delivery.

## Preconditions

- Migration 022 is applied to the same persistent control-plane database used by npm registry and ingestion workers.
- The npm provider is enabled.
- The parent tarball artifact is exactly state available_verified and redistribution_status approved, with license evidence and a locally present, digest-verified content-addressed object.
- The private object store, quarantine directory and fail-closed ClamAV scanner are configured.
- The operator has reviewed the parent package license before starting extraction.

## Command

Configure the shared DSN, object store, quarantine root and ClamAV endpoint from deploy/env/npm-file-extraction.env.example, then run:

```sh
php bin/extract-npm-package-once.php --artifact-id='<verified-parent-artifact-uuid>'
```

There is no recurring timer and no automatic extraction of every npm package. The command accepts one exact parent artifact ID.

## Stored file policy

The extractor reads the verified private tarball, revalidates package name/version and archive structure, and streams each regular file to a random mode-0600 quarantine file. It never uses an archive member path as a filesystem destination and never runs package scripts.

Only a bounded static-file allowlist is stored: JavaScript, CSS, JSON/source maps, HTML, SVG, common raster images, WOFF/WOFF2/TTF/OTF, WASM, XML, text, web manifests, PDF and common license/notice files. Executables, shell scripts, native modules and unknown file types are skipped.

Limits:
- 25 MiB per stored file.
- 250 MiB stored files per package version.
- 5,000 stored files per package version.
- 10 GiB aggregate extracted-file storage.
- The quota lock serializes extraction runs so the aggregate storage ceiling cannot be exceeded by concurrent workers.
- Each extracted file is scanned independently; scanner failure is fail-closed. An infected file quarantines the parent tarball and every previously extracted file candidate from that package.

## Rights and publication

Every extracted file is stored privately by SHA-256 with computed SHA-256/SHA-384/SHA-512 SRI and scanner provenance. Each row begins in pending_rights_review with redistribution_status pending. Parent package license approval is not automatically inherited as file-level redistribution permission; operators must review file-level notices and third-party assets separately.

File-level rights review is now available through operator-only routes:

- `GET /v1/operator/npm/package-files/review-queue?limit=100` lists candidates only while the parent tarball remains verified, rights-approved and the npm provider is enabled.
- `POST /v1/operator/npm/package-files/{fileId}/decision` accepts `approve`, `deny` or `revoke`. Approval requires an independently reviewed SPDX-listed license, an HTTPS evidence URL on an approved licensing host and attribution text. Parent-package approval is not inherited.
- Every decision is audited against the parent artifact with the exact file ID, path, digest and resulting rights state. Already approved files can be revoked and quarantined.

Approved files can now be served from the CDN hostname using an immutable jsDelivr-compatible npm coordinate:

```text
https://cdn.raasaad.ir/npm/<package>@<exact-version>/<file-path>
https://cdn.raasaad.ir/npm/@scope/<package>@<exact-version>/<file-path>
```

For example, a scoped package file may use `https://cdn.raasaad.ir/npm/@scope/widget@1.2.3/dist/index.js`. The route serves only a file whose own rights state is approved, whose parent tarball remains approved and whose private content-addressed object passes digest/size checks. To check multiple exact file coordinates before changing a site, POST a JSON body with a `files` array to `/v1/cdn/npm/files/availability`. The response returns a local URL and all three SRI values only for files whose object and integrity metadata verify; unavailable files return `available=false` and `url=null`. It supports GET/HEAD/OPTIONS, CORS, ETag and Nginx byte ranges. Cache lifetime is deliberately bounded to five minutes so revocation and parent-rights changes propagate quickly. There is no upstream fallback.

This file route does not rewrite npm packuments or provide every jsDelivr API feature. The read-only npm registry still serves package metadata and exact tarballs separately; a complete npm CLI plus static-file dependency closure test remains pending. If a parent package is revoked or its evidence/policy changes during extraction, pending file candidates are quarantined or kept unavailable.
