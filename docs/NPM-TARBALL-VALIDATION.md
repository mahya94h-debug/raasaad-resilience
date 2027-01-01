# npm tarball streaming and validation primitives

This stage adds security primitives only. It does not enqueue downloads, fetch any package, approve rights, or publish npm package files.

## Streaming transfer

`SafeHttpStreamFetcher` writes directly to a pre-created private quarantine file; it does not buffer package bytes in PHP memory. It is restricted to HTTPS on the exact `registry.npmjs.org` host, resolves and pins public DNS addresses, rejects mixed/private DNS answers, disables ambient proxies, verifies TLS, manually revalidates same-origin redirects, and enforces a hard byte ceiling (maximum configurable ceiling: 100 MiB). Cross-origin redirects, query strings, encoded traversal and unsupported path encodings are rejected.

The production transport uses cURL's write callback and bounded disk writes. The injectable transport is only for deterministic tests.

## Archive validation

`NpmTarballValidator` inspects gzip-compressed tar streams without extracting files. It validates gzip magic, tar header checksums, numeric fields, end markers, member paths under the required `package/` root, duplicate/case-colliding paths, entry count, per-file size, total expanded size and compression ratio. It rejects symbolic/hard links, devices, sparse files, global PAX metadata and unsupported tar entry types. Bounded local PAX path/size records and GNU long-name records are supported. No lifecycle script, package code or downloaded executable is run.

Validation is structural, not a malware or rights decision. The operator-gated ingestion stage now verifies all stored strong SRI digests over the exact downloaded bytes, requires `package/package.json` to match the exact package/version coordinate, scans fail-closed, re-checks rights/provider/source/integrity immediately before publication, stores by SHA-256 and audits the decision. Delivery remains disabled until a separate npm-compatible read API is complete.

## Conservative operating limits

Initial ceiling is 100 MiB compressed, 500 MiB expanded, 100 MiB per member, 20,000 members and 200:1 compression ratio. These are safety ceilings, not promises that every npm package is mirrorable. Packages outside the limits are skipped and reported, not partially published.


## Safe file extraction primitive

The validator also exposes an opt-in extractFiles callback. It first re-validates the complete gzip/tar archive and then streams each regular file to a randomly named, mode-0600 temporary file inside a caller-provided private quarantine directory. The callback receives only the validated package-relative path, temporary file path and exact byte count. Archive member names are never used as filesystem destinations.

The extraction pass supports the same bounded PAX path/size and GNU long-name records as validation, and rejects links, devices, special entries, traversal, duplicate/case-colliding paths, oversized members and truncated streams. Temporary files are removed even when the callback fails. No package scripts or code are executed.

This is a low-level primitive only. It is not yet wired to automatic npm package extraction, public static-file serving or file-level redistribution approval. Extracted bytes must remain private and rights-pending until a separate reviewed workflow is implemented.
