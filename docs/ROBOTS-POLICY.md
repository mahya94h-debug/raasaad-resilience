# Robots policy evaluator

The control-plane repository includes a deterministic parser/evaluator for an already-fetched robots.txt document. It does not perform network requests and must not be treated as a fetcher.

## Behaviour

- Selects the most specific matching user-agent group; wildcard groups are fallback only.
- Evaluates Allow and Disallow rules using longest-match precedence; Allow wins equal-length ties.
- Supports wildcard and terminal end-anchor path-pattern operators.
- Parses the common Crawl-delay and Request-rate extensions with bounded values.
- Rejects malformed, absolute and protocol-relative request paths.

## Worker integration requirements

A future fetch worker must fetch robots.txt through the same SSRF-safe resolver used for page requests, cache it per origin with bounded freshness, fail closed on policy-fetch errors according to the source policy, enforce crawl delay/request rate across workers, and record the policy decision/version in capture provenance. This class alone does not provide any of those network or distributed enforcement controls.
