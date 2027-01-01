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

This stage does not create public URLs, does not alter the npm registry packument, does not publish static files and does not provide jsDelivr-compatible file routes. Those require a separate file-level review and delivery stage. If a parent package is revoked or its evidence/policy changes during extraction, pending file candidates are quarantined or kept unavailable.


## Independent file-level rights review

The operator API exposes:

- `GET /v1/operator/npm/files/review-queue` — pending extracted files, package/version/path, digest/SRI, media type and parent-license context.
- `POST /v1/operator/npm/files/{file-id}/decision` — `approve`, `deny` or `revoke` using the operator bearer token.

An approval must include an allowlisted SPDX license ID, a canonical HTTPS evidence URL from the configured evidence-host allowlist, and attribution text. The service rechecks parent package eligibility, npm provider enablement, private object presence, SHA-256 object binding and all three SRI digests before marking the individual file available_verified. The parent package's license is shown only as context and is never copied into the file's rights fields. Denied/revoked files cannot be silently reapproved; missing objects or malformed integrity metadata are quarantined.

This review API still does not expose a public file URL. Public npm package-file delivery is a separate stage and must recheck both the file decision and parent package rights on every request.
