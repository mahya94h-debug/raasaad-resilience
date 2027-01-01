# WARC response records

The one-shot capture worker stores each successful HTTP response as an uncompressed WARC 1.1 response record inside the private content-addressed object store.

## Record contents

- A WARC 1.1 response record with unique UUID record ID, UTC timestamp and final same-origin target URI.
- An embedded HTTP/1.1 status line, validated response headers and exact payload bytes.
- `WARC-Block-Digest` over the complete embedded HTTP response and `WARC-Payload-Digest` over the response body, both SHA-256 encoded as unpadded Base32.
- Correct byte-based WARC and HTTP `Content-Length` fields. Hop-by-hop headers and malformed/injected header values are omitted.

The object-store key and control-plane completion digest are SHA-256 of the complete WARC record bytes, not just the page payload. Repeated identical records can deduplicate only when the complete WARC bytes are identical; each record includes a unique ID and timestamp, so normal repeated captures are separate objects.

## Current scope

This is one response record per capture. Request records, revisit/deduplication records, gzip container files, payload extraction, malware scanning, retention and full restore are not implemented. A private, single-object payload extraction drill is available; it does not restore a website or serve recovered content. A strict WARC response verifier and a bounded-memory, atomically published CDXJ index rebuild command are now included. The CDXJ index is private metadata; it is not an archive-serving endpoint. Objects remain private and must not be served directly.
