# npm-compatible local registry read API

This stage adds a read-only npm registry surface on the CDN host. It serves only package versions whose tarballs are already `available_verified`, rights-approved, and present in the private content-addressed object store. It never proxies a cache miss to npmjs.org.

## Routes

- `GET /npm/<package>` — abbreviated npm install packument (`application/vnd.npm.install-v1+json`).
- `HEAD /npm/<package>` — metadata headers without the body.
- `GET /npm/<package>/-/<version>.tgz` — exact locally stored package tarball.
- `HEAD /npm/<package>/-/<version>.tgz` — tarball representation headers.

For scoped packages, the scope separator must be percent-encoded as npm clients normally send it, for example `/npm/%40scope%2Fpackage`. The generated tarball URL preserves the same encoded coordinate.

## Read and integrity policy

- The npm provider must be explicitly enabled.
- The package must have a current, non-deleted metadata snapshot in the npm change queue.
- Only versions with an approved artifact, matching SHA-256 object key, valid strong SRI records and a present private object are included in the packument.
- Versions not available locally are omitted. Dist-tags pointing at omitted versions are removed; `latest` is moved to the highest remaining version if needed.
- Every returned `dist.tarball` is rewritten to the RaaSaaD host. `dist.integrity` is rebuilt from the integrity digests calculated over the exact stored bytes; unverified SHA-1 `shasum` metadata is omitted.
- Missing or size-mismatched objects are quarantined and audited. There is no origin fallback, transparent proxy, arbitrary URL fetch, or attempt to repair from npmjs during a request.
- Tarballs use ETag, Range support through the private Nginx internal redirect, `nosniff` and a one-hour cache lifetime to limit stale access after rights changes. Packuments use ETag and a 60-second cache lifetime.

The npm CLI does not need RaaSaaD credentials. The read API is public but host-restricted to `cdn.raasaad.ir`. It is not a full implementation of every npm registry endpoint: search, publish, dist-tag mutation, audit endpoints and account APIs are deliberately not exposed.

## Configure a project

For a new install, configure the registry explicitly:

```ini
# .npmrc
registry=https://cdn.raasaad.ir/npm/
```

Then run:

```sh
npm install --registry=https://cdn.raasaad.ir/npm/
```

For scoped packages, the same registry can be used unless the project intentionally configures a different `@scope:registry` mapping. Keep exact versions and integrity data in the lockfile.

### Existing lockfiles

An existing `package-lock.json` may contain `resolved` URLs pointing directly to `registry.npmjs.org`. Changing `.npmrc` alone is not a guarantee that every existing resolved URL will be rewritten. Migrate lockfiles deliberately, replace only registry origins for packages confirmed present in RaaSaaD, preserve exact package/version paths and integrity hashes, then review the diff. Do not globally rewrite arbitrary Git, file, URL or private-registry dependencies.

Before declaring a site outage-ready:

1. Ensure every direct and transitive package/version in the lockfile is available locally.
2. Update the lockfile's `resolved` values to the exact RaaSaaD tarball URLs while preserving integrity values.
3. Run `npm ci` with upstream egress blocked and verify no request attempts reach npmjs.org.
4. Test optional dependencies, platform-specific packages and scoped names.
5. Keep the original lockfile/configuration in version control so migration can be reversed.

RaaSaaD never runs npm lifecycle scripts. As with any npm registry, the consuming machine may execute package lifecycle scripts according to its own npm configuration; operators should review dependencies and choose an appropriate `ignore-scripts` policy for their environment.

## Not yet provided

- A complete npm search/publish/admin API.
- A dependency-graph completeness checker and automatic lockfile migration tool.
- A public package download SLA, DNS/TLS provisioning, production deployment or capacity guarantee.
- Multi-node object replication, purge propagation and catalog/object reconciliation.

The provider remains disabled by default and no migration or production service is activated by this code change.
