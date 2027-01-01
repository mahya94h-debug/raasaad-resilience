# Robots policy evaluator

The control plane includes a deterministic parser/evaluator and a dedicated operator-authenticated ingestion endpoint. `SafeHttpFetcher` can retrieve robots.txt through the pinned HTTPS path; automatic scheduled refresh and submission to the ingestion endpoint are not yet wired. The ingestion endpoint itself never performs network requests.

## Behaviour

- Selects the most specific matching user-agent group; wildcard groups are fallback only.
- Evaluates Allow and Disallow rules using longest-match precedence; Allow wins equal-length ties.
- Supports wildcard and terminal end-anchor path-pattern operators.
- Parses the common Crawl-delay and Request-rate extensions with bounded values.
- Rejects malformed, absolute and protocol-relative request paths.

## Worker integration requirements

A future fetch worker must fetch robots.txt through the same SSRF-safe resolver used for page requests, cache it per origin with bounded freshness, fail closed on policy-fetch errors according to the source policy, enforce crawl delay/request rate across workers, and record the policy decision/version in capture provenance. This class alone does not provide any of those network or distributed enforcement controls.


## Trusted policy ingestion

- `POST /v1/operator/sources/{sourceId}/robots-policy` accepts only `fetchStatus` and, for an available response, `robotsTxt`. It uses the dedicated operator credential; service and worker tokens are rejected.
- The document is limited to 12,000 bytes. Crawl-delay is parsed for the configured `raasaad-crawler` token; callers cannot supply a numeric delay directly.
- The control plane stores the bounded document, SHA-256 digest, check timestamp, availability state and parsed delay. A failed fetch is recorded as `unavailable` and clears the old document and delay.
- Sources with `robotsRequired=true` are not eligible for worker claims until an `available` policy has been ingested. This is fail-closed; a policy fetch failure therefore pauses new claims for that source. Before issuing a lease, the control plane evaluates the stored Allow/Disallow rules against the queued path and rejects disallowed captures.
- The ingestion endpoint does not fetch URLs, resolve DNS or follow redirects. Use `SafeHttpFetcher` for retrieval; do not bypass its DNS validation and socket pinning.
