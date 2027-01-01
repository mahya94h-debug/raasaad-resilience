# npm tarball candidate discovery

This stage converts already-fetched npm packument snapshots into **review-only** artifact candidates. It does not download tarballs, approve rights, or publish package bytes.

## Candidate policy

- Only packages present in the durable npm change queue with a current, non-deleted metadata snapshot are considered. The root package name and each version manifest's package/version identity are revalidated before candidate creation.
- At most 25 versions per package and 100 packages per invocation are considered. The latest dist-tag is considered first, followed by descending version order.
- Only exact semantic versions, HTTPS tarball URLs on `registry.npmjs.org`, and valid SHA-256/SHA-384/SHA-512 Subresource Integrity values are accepted. SHA-1-only packages are skipped.
- Scoped package coordinates are preserved as a namespace plus package name. No package name or source URL is accepted from a public caller.
- Candidates are inserted idempotently into the common CDN artifact catalog. Their redistribution status is always `pending` and state is `discovered`. An npm license field is metadata, not permission to redistribute.
- Candidate audit records include the metadata digest and integrity evidence. No network request is made by this stage.

## Run

```sh
php bin/sync-npm-candidates-once.php --limit=10
```

The provider must be explicitly enabled and migration 019 must be applied to the same persistent control-plane database used by the metadata worker. The systemd service/timer templates are provided but are not installed or enabled by this repository change.

## Next security gate

Before downloading a candidate, an operator must review actual license/notice evidence and approve redistribution. The separate operator-gated ingestion stage then performs bounded streaming transfer, strong SRI verification, non-extracting gzip/tar validation, exact package-manifest identity checks, fail-closed malware scanning and private SHA-256 object storage. See [npm tarball ingestion](NPM-TARBALL-INGESTION.md).
