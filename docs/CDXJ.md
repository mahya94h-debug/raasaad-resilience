# CDXJ index

The WARC store contains one uncompressed WARC 1.1 response record per content-addressed object. The CDXJ index is a rebuildable, private lookup layer over those records; it is not the source of truth and must never be exposed as a public archive endpoint.

## Verification

Every object is opened through the content-addressed store, which checks its SHA-256 object name against the full bytes. The WARC verifier then validates the WARC 1.1 header, record ID, UTC timestamp, HTTPS target URI, exact WARC block length and terminator, embedded HTTP status/header framing, HTTP content length, block digest and payload digest. Invalid or unexpected objects abort the rebuild.

## CDXJ layout

Each line has the standard shape:

```text
SURT-URLKEY YYYYMMDDhhmmss {"url":"https://…","status":"200","digest":"sha256:…","blockDigest":"sha256:…","filename":"<object-sha256>","offset":0,"length":1234,"recordId":"urn:uuid:…","mime":"text/html"}
```

The URL key is a SURT-style reversed host followed by the path and query, for example `org,example)/news?id=1`. Each WARC object is a single record, so `offset` is zero and `length` is the complete WARC object length. The object path is `OBJECT_STORE_ROOT/{first-two-hex}/{full-sha256}`. The payload digest and block digest are explicit SHA-256 Base32 values.

## Rebuild behavior

Run:

```sh
php bin/rebuild-cdxj.php --chunk-size=5000
```

Set `RESILIENCE_OBJECT_STORE_ROOT` and `RESILIENCE_CDXJ_INDEX_PATH`. Chunk size is bounded from 1 to 50,000. The builder:
- streams object digests rather than materializing the full store;
- verifies each object and WARC record before indexing;
- sorts bounded chunks and performs a k-way merge, keeping memory bounded;
- writes a temporary index beside the destination and atomically renames it only after a successful complete rebuild;
- preserves the previously published index if any object or WARC record is corrupt.

The output includes record count, byte length and SHA-256. A lock file prevents concurrent rebuilds. The default systemd timer rebuilds daily; operators can also invoke the command manually in staging. Keep the index outside the object store and outside all web document roots.

This index is not yet a query API, replay engine or public access path. Access authorization, safe response serving, tenant filtering, retention/deletion reconciliation and restore workflows remain separate work.
