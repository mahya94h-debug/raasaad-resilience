# CDN catalog and API contract

Status: read-only search/status routes and verified asset delivery are implemented in repository code. They are not production-live until CDN DNS, TLS, Nginx routing, persistent storage, capacity and outage tests pass.

## Public read API

Base path proposal: `/v1/cdn`.

### Search catalog

`GET /v1/cdn/search?q=<term>&provider=<id>&type=<asset-type>&limit=<n>&cursor=<opaque>`

Returns only exact, rights-approved, locally verified artifacts from providers that are currently enabled. Results never include discovered/denied entries, private ingestion locations, credentials or internal storage paths. CDNJS URLs use the provider route; Google Fonts URLs use the dedicated /fonts/google/{family}/{version}/{file} route.

### Read exact artifact metadata

`GET /v1/cdn/artifacts/{provider}/{coordinate}/{version}/{path...}`

Returns metadata only when the exact immutable coordinate exists. The response includes provider, normalized coordinate, exact version/ref, relative file path, availability state, media type, byte size, SHA-256, SRI (when applicable), license identifier/evidence URL, attribution, source provenance, retrieved-at and verification timestamp.

### Read Google Fonts family availability

`GET /v1/cdn/fonts/google/availability?family=<exact-family-name>`

Returns up to ten latest CSS2 snapshots for an enabled family, with per-face style/weight/unicode-range and verified local availability. The generated `stylesheetUrl` is non-null only when every face in that exact snapshot is approved, verified, bound to the exact discovered upstream source and present in the private content-addressed store. The response never exposes upstream URLs or object-store paths. The endpoint is read-only and restricted to the CDN hostname.

### Read service coverage/status

`GET /v1/cdn/status`

Returns timestamped aggregate counts for available assets from enabled providers, separately reports verified assets stored under disabled providers, and reports provider enablement. Coverage remains null until an observed-dependency denominator and measurement window exist. It must not leak customer domain names or per-tenant dependency inventories. The response separates availableVerified/storedBytes from inactiveAvailableVerified/inactiveStoredBytes so a disabled provider is never represented as publicly available.

## Artifact delivery

The artifact hostname is separate from the control-plane API. It serves only a catalog entry whose provider is enabled, state is `available_verified`, redistribution status is approved and private object matches the recorded digest/size. The public route is a deterministic mapping to one immutable coordinate. A missing object, metadata mismatch, disabled provider, revoked rights or quarantine state fails closed. CDNJS and Google Fonts WOFF2 binary routes are implemented. The Google Fonts CSS route generates stylesheets only when every face in the exact snapshot is locally verified and rights-approved; no origin fallback exists.

## Internal operator API

Provider sync, ingestion enqueue, retry, quarantine release, takedown, license review and policy changes are operator/service-only. They require scoped authentication, audit events, idempotency keys and explicit quotas. Public consumers cannot submit arbitrary source URLs or trigger arbitrary fetches.

## Canonical metadata fields

- `artifact_id`: opaque stable internal identifier.
- `provider_id`: allowlisted provider adapter.
- `namespace`, `name`, `version`, `path`: normalized source coordinates.
- `immutable_ref`: exact registry version or resolved commit/release digest.
- `source_uri`: canonical upstream provenance URI; never used as a public proxy target.
- `license_id`, `license_evidence_uri`, `attribution_text`, `redistribution_decision`, `policy_revision`.
- `media_type`, `byte_size`, `sha256`, optional `sri_sha256`, `sri_sha384`, `sri_sha512`.
- `object_key`: internal content-addressed key; never returned to public clients.
- `state`: `discovered`, `eligible_pending_ingestion`, `ingesting`, `available_verified`, `quarantined`, `denied_rights`, `stale`, `withdrawn`.
- `retrieved_at`, `verified_at`, `last_seen_upstream_at`, `created_at`, `updated_at`.

## State transitions

- Discovery may create `discovered`; it cannot publish bytes.
- Rights approval and policy eligibility may move an entry to `eligible_pending_ingestion`.
- A leased ingestion job may move it to `ingesting`.
- Successful validation, rights re-check, object publication and manifest verification are all required before `available_verified`.
- Any scan failure, digest mismatch, rights revocation or takedown moves the artifact to `quarantined` or `withdrawn` and blocks delivery immediately.
- Reinstatement requires a new audit event and a fresh verification cycle.

## Cache and integrity semantics

- Exact-version responses use immutable cache headers only while the manifest is immutable and rights remain active.
- Rights revocation and security quarantine require purge/deny propagation independent of long-lived browser cache policy; the operational design must include this limitation.
- ETag is derived from the exact stored representation or a stable manifest digest.
- SRI is computed from the exact bytes delivered, not copied blindly from an upstream URL if transformations occur.
- No minification, concatenation, transpilation or rewriting is allowed in the initial MVP.

## Pagination, limits and errors

- Enforce bounded page size, query length and response size.
- Use opaque cursors bound to a stable ordering and filter set.
- Return stable machine-readable error codes; distinguish not found, not eligible, quarantined, rate limited and temporary service failure without exposing private state.
- Apply per-IP and global limits; publish documented limits and contact/abuse process before public launch.

## Compatibility

The catalog may resolve legacy provider coordinates to canonical RaaSaaD coordinates for migration assistance. It must not make a public request to the original CDN on a cache miss. Compatibility mappings are metadata, not proxy routes.
