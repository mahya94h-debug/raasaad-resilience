# npm registry replication follower

## Scope of this stage

RaaSaaD now has a bounded, resumable follower for the official npm replication change feed. This stage discovers package identifiers and records upstream change/deletion events. It does **not** download package metadata documents or tarballs, approve redistribution, or publish npm files.

The current official replication endpoint is:

```text
GET https://replicate.npmjs.com/registry/_changes?since={sequence}&limit={n}
```

The follower uses the documented `since` and `limit` parameters. It does not use `include_docs`, attachments, legacy `skimdb.npmjs.com`, or streaming feed modes. npm's migration notice and replication migration guide identify these older options as deprecated/unsupported. Package documents are obtained separately from `https://registry.npmjs.org/{package}` when a later prioritization stage authorizes metadata retrieval.

References:
- https://github.com/npm/registry/blob/main/docs/REPLICATE-API.md
- https://github.com/orgs/community/discussions/152515
- https://github.com/npm/registry/blob/main/docs/responses/package-metadata.md
- https://docs.npmjs.com/policies/crawlers/

## Checkpoint and queue semantics

- Provider `npm` remains disabled by default. No upstream request is made until an operator explicitly enables it under an approved policy revision.
- The initial cursor is `0`, allowing a complete feed traversal. Large initial backlogs are consumed in bounded pages (default 1,000 changes; hard maximum 10,000).
- The feed's decimal `last_seq` is persisted as a string (never a floating-point number), preserving exact integer precision.
- Package change rows and the new sequence cursor are committed in one database transaction. A failure rolls back both, so no page can be acknowledged without its queue events being durable.
- The queue is idempotent by package name. Repeated changes update the last-seen sequence rather than creating duplicate package rows.
- Deletion events mark a package `withdrawn`; a later non-deletion event returns it to `pending`.
- Malformed identifiers, revisions, sequence values, response shapes and oversized responses fail closed.
- The worker uses the existing DNS-pinned HTTPS fetcher and only the exact `replicate.npmjs.com` host.

The database table `resilience_npm_change_queue` is a discovery queue, not a package cache. Its `pending` rows are candidates for the next metadata-fetch/prioritization stage.

## Runtime and activation gates

One-shot command:

```sh
php bin/sync-npm-replication-once.php --limit=1000
```

The systemd service/timer templates are disabled until installed and explicitly enabled by an operator. Apply migration 017 using the reviewed migration process first. Install `deploy/env/npm-replication.env.example` as `/etc/raasaad-resilience/npm-replication.env`, root-owned mode 0640, and set its DSN to the exact same persistent control-plane database used by the API and other workers. Do not leave the DSN unset: the application fallback is a per-release SQLite file and would silently create a disconnected catalog.

Enable only after confirming:
1. migration 017 is applied to the shared database;
2. the npm provider row is explicitly enabled with a reviewed policy revision;
3. the worker DB identity has least-privilege access to provider state, sync state and the npm queue;
4. the official replication endpoint is reachable and its rate/response behaviour is monitored.

No production host is modified by this repository change. The separate bounded metadata worker is documented in [NPM-PACKAGE-METADATA.md](NPM-PACKAGE-METADATA.md). It retrieves abbreviated packuments for queued public package IDs; it still does not fetch tarballs, approve redistribution, or publish package files.
