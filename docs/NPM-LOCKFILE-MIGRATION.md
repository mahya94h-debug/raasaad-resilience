# npm lockfile migration tool

This tool helps a site owner move an existing npm v2/v3 lockfile to the RaaSaaD local registry without uploading the lockfile itself.

## What is sent to RaaSaaD

The tool reads the lockfile locally and sends only batches of up to 100 package names, exact versions and existing integrity strings to `POST https://cdn.raasaad.ir/v1/cdn/npm/availability`. It does **not** send the lockfile, project name, file paths, resolved URLs, credentials, source code, environment variables or package contents. External dependency URLs are not included in the report; only their hostnames are reported locally.

The API returns availability only for exact versions whose tarballs are approved, verified and present in the private object store. If an existing lockfile integrity value is supplied, all strong hashes in it must match the locally verified package bytes. SHA-1-only integrity is insufficient. No upstream lookup or fallback occurs.

## Run

Requirements: PHP CLI with cURL, a valid system CA bundle, and network access to `cdn.raasaad.ir`.

```sh
php bin/migrate-npm-lockfile.php \
  --input=package-lock.json \
  --output=package-lock.raasaad.json
```

The default output is `package-lock.raasaad.json` beside the input. The original file is never overwritten by default. If any npm package version is missing, any entry is ambiguous, or any external dependency remains, the report is incomplete and **no output file is written**.

`--allow-partial` explicitly permits a partial output. This is not outage-ready; missing packages and external dependencies remain unchanged. Review the report before using it.

For an intentional in-place migration, first commit or back up the original file, then use both `--in-place --overwrite`. The output is written atomically. The tool supports lockfile v2/v3 only; it does not rewrite v1 lockfiles.

## What is rewritten

- Only lockfile entries whose `resolved` URL is exactly HTTPS `registry.npmjs.org`, plus ordinary npm package entries with no `resolved` URL, are candidates.
- Git, file, private-registry and other external URLs are left untouched.
- Exact package name and version are preserved.
- `resolved` is changed to the exact RaaSaaD tarball URL only when the availability API confirms the local object and integrity.
- Existing integrity is preserved when it matches. If integrity is absent, the locally calculated SHA-512/SHA-384/SHA-256 integrity values are added.
- Dependencies not present in RaaSaaD are never silently substituted with another version.

The migration report counts local candidates, rewrites, missing versions, skipped entries and external dependencies. It does not expose private URL paths or credentials.

## Required validation before outage readiness

1. Mirror every direct, transitive, optional and platform-specific package/version required by the lockfile.
2. Review all external dependencies reported by the tool. Git, file and private registries need their own independent mirror strategy.
3. Review the lockfile diff; verify no package version changed and all integrity values remain present.
4. Run `npm ci` with upstream egress blocked and verify no request attempts reach npmjs.org or any other external package source.
5. Test the production platform/architecture matrix and optional dependencies.
6. Keep the original lockfile and `.npmrc` under version control so migration is reversible.

This tool does not run npm scripts, install packages, edit `.npmrc`, or contact private registries. It only creates a reviewed lockfile copy. The local registry and availability endpoint are repository code and are not production-live until the separate DNS/TLS/Nginx/capacity release gates pass.
