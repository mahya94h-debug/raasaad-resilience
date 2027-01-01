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

Before downloading any candidate, the implementation must add bounded streaming transfer to quarantine (not in-memory buffering), exact upstream SRI verification, a safe gzip/tar validator that rejects traversal, links and special files without extracting, fail-closed malware scanning, per-package and global byte budgets, rate/concurrency limits, and immutable manifest publication. Only then can an operator review a candidate's actual license/notice evidence and approve redistribution. The current generic artifact ingestion path is not yet considered sufficient for npm tarballs.
