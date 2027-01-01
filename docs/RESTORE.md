# Safe WARC restore drill

This command performs a private restore drill for one content-addressed WARC response object. It verifies the complete object SHA-256, WARC record framing, embedded HTTP content length, WARC block digest and payload digest before extracting the response payload.

## What it produces

For each successful run, the command atomically publishes a new private directory under the configured restore staging root:

- `payload.bin`: byte-identical HTTP response body, mode 0600.
- `manifest.json`: source URI, WARC record ID/date, HTTP status, MIME type, object digest, WARC digests, payload byte length and payload SHA-256, mode 0600.

The directory is created with mode 0700. The output path is based only on the object digest and a random suffix; it never uses the captured URL as a filesystem path. Existing bundles are never overwritten. If verification or writing fails, the temporary directory is removed and no partial bundle is published.

This is a payload extraction drill, not a full HTTP replay, website restore or public-serving path. Response headers other than the status and MIME metadata are not replayed. Malware scanning, content validation, tenant authorization, approval workflow, retention reconciliation and production restore orchestration are still required before any recovered content can be used or exposed.

## Manual run

Set:

- `RESILIENCE_OBJECT_STORE_ROOT` to the private object store.
- `RESILIENCE_RESTORE_STAGING_ROOT` to a private, pre-created staging directory.

Run with a dedicated restorer identity that can read the object store but can write only to the staging directory:

```sh
OBJECT_SHA256='replace-with-the-exact-lowercase-object-sha256'
php bin/restore-warc.php "$OBJECT_SHA256"
```

With the supplied systemd template, start a one-shot restore by exact object digest:

```sh
systemctl start "raasaad-resilience-restore@${OBJECT_SHA256}.service"
journalctl -u "raasaad-resilience-restore@${OBJECT_SHA256}.service"
```

The service has no network address families, mounts the object store read-only, and can write only to the private restore staging directory. The instance digest is validated again by the PHP command. Do not start it with a value copied from an untrusted shell or request without first confirming it is the intended lowercase SHA-256 object ID.

## Verification after restore

1. Read the generated manifest and confirm the source URI and record ID match the expected capture.
2. Run `sha256sum payload.bin` and compare it with `payloadSha256` in the manifest.
3. Confirm the WARC object digest matches the CDXJ filename and the expected control-plane capture digest.
4. Keep the staging directory private. Never move it under a web document root or publish the payload directly.
5. Record the drill result and elapsed time as input to RPO/RTO planning.

The drill validates single-object extraction only. It does not prove that the database, index, secrets, or an entire tenant dataset can be recovered. A complete restore drill must also recover and reconcile those dependencies from independently protected backups.
