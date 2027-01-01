# npm tarball ingestion — operator-gated

This stage connects the previously separate npm metadata, candidate, transfer, archive-validation and private object-store components. It is intentionally a **manual, one-artifact operation**. It does not create an automatic bulk downloader, enable the npm provider, apply migrations, or publish a public npm registry.

## Eligibility and rights

Immediately before transfer, the service requires all of the following:

- The artifact belongs to provider `npm`.
- Its state is `eligible_pending_ingestion` and redistribution status is `approved`.
- A license identifier and license evidence URI are present.
- The npm provider is explicitly enabled.
- The source URI remains the exact HTTPS `registry.npmjs.org` host/path accepted by the streaming fetcher.
- At least one strong SHA-256, SHA-384 or SHA-512 SRI value is stored.

An operator must first review the actual license and attribution evidence through the existing operator review process. An npm `license` metadata field alone is not permission to redistribute. Rights can be revoked at any time; the service re-reads provider and rights state inside the final publication transaction and publishes only if the artifact remains eligible and the immutable source/SRI metadata has not changed.

## Bounded transfer and validation

- Streams to a mode-0600 private quarantine file; no in-memory tarball buffering.
- Maximum compressed size is 100 MiB, configurable only downward.
- HTTPS only, exact npm registry host, public DNS pinning, TLS verification, no ambient proxy, same-origin redirects only, and bounded timeouts/redirects.
- Accepts only gzip/octet-stream response media types.
- Verifies every strong SRI digest present in the candidate before scanning.
- Validates gzip/tar structure without extracting files or executing package scripts.
- Rejects traversal, duplicate/case-colliding paths, links, special files, unsupported tar types, oversized entries, excessive expanded size, excessive compression ratio and malformed metadata.
- Requires `package/package.json` and verifies its exact package name and version against the approved catalog coordinate.
- Requires a clean ClamAV result. Scanner outage is a hard failure and leaves the candidate retryable; an infected result quarantines it.
- Stores the original tarball bytes under SHA-256 in the private content-addressed store and verifies the stored digest.
- Uses an artifact-specific process lock to prevent duplicate concurrent downloads.
- Audits successful publication and quarantine decisions.

A failed final rights/state check can leave an unreferenced private content-addressed object. It cannot become publicly addressable; the object-store audit/reconciliation stage must account for such orphans before any cleanup policy is introduced.

## Run one approved artifact

Apply migration 019 to the same persistent control-plane database used by the API and npm metadata workers. Configure a dedicated worker identity, private object and quarantine roots, and ClamAV. Install the environment file root-owned with mode 0640. Never use the per-release SQLite fallback for a multi-service deployment.

```sh
php bin/ingest-npm-tarball-once.php --artifact-id=APPROVED_ARTIFACT_UUID
```

An optional systemd template is provided:

```sh
systemctl start 'raasaad-resilience-npm-ingest@APPROVED_ARTIFACT_UUID.service'
```

Do not enable a timer or run this against the production search/crawler host without a separate topology, capacity, rights and security approval. The template is not installed or enabled by this repository change.

## Explicit non-goals

- No automatic ingestion of every npm package or version.
- No npm install/pack scripts, lifecycle hooks, build tools or package code are executed.
- No archive extraction occurs.
- No public npm-compatible metadata or tarball endpoint is enabled by this stage.
- No upstream fallback is added to the eventual local registry path.
- No database migration or production deployment is performed by CI or by this change.

Next: implement the npm-compatible read-only registry surface, preserve lockfile/integrity semantics, and prove `npm ci` against only locally stored objects with upstream access disabled.
