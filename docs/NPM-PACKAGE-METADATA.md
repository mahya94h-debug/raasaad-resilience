# npm package metadata ingestion

## Scope

This stage consumes the durable package identifiers discovered by the official npm replication follower and retrieves the abbreviated package metadata document (packument) from `registry.npmjs.org`. It records the exact metadata snapshot, version count, latest dist-tag, upstream modified timestamp and a SHA-256 digest. The complete bounded abbreviated JSON document is retained so a later policy-reviewed stage can derive exact version manifests and dependency edges without repeating discovery.

The connector requests npm's documented abbreviated install metadata using `application/vnd.npm.install-v1+json`, not the potentially much larger full document. Responses are capped at 10 MiB. Package names and returned names must match exactly, scoped package separators are encoded, and every listed version must contain a matching package/version identity and a tarball URL on the exact official npm registry host. Integrity values, license field lengths and dependency maps are validated. License strings are evidence to review, not automatic redistribution approval.

Official metadata contract: https://github.com/npm/registry/blob/main/docs/responses/package-metadata.md

## Worker

One-shot command:

```sh
php bin/sync-npm-metadata-once.php --limit=10
```

The systemd service/timer templates are `raasaad-resilience-npm-metadata.service` and `.timer`. The worker is disabled unless the npm provider row is explicitly enabled. It reuses the same shared database DSN as the replication follower and requires migration 018.

The worker processes at most 100 package names per invocation (default 10). Successful metadata is stored in `resilience_npm_package_metadata` and the queue row becomes `metadata_fetched`. Failed requests remain pending with a bounded error code for retry. A concurrent deletion or newer replication event prevents a stale metadata response from being committed.

## Explicit non-goals

- No tarball is downloaded in this stage.
- No license is approved automatically, including MIT/Apache/BSD identifiers.
- No artifact is added to the public CDN catalog or delivery path.
- No private or authenticated registry is accessed.
- No package metadata is treated as proof that redistribution is permitted.

Tarball ingestion must be a separate bounded worker, use the exact registry tarball URL and upstream SRI/integrity, preserve notices, require operator rights approval, scan in quarantine, and publish only verified immutable objects.
