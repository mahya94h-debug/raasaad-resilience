# Public IP address policy

This module classifies literal IPv4 and IPv6 addresses before a future fetch worker connects to them.

## Rules

- Accept only globally routable address space.
- Reject private, loopback, link-local, shared-address, documentation, benchmarking, multicast, reserved and special-purpose ranges.
- IPv6 is allow-listed to global unicast space and then excludes special-purpose/documentation ranges.
- Reject IPv4-mapped IPv6, scoped IPv6 literals and malformed addresses.
- A DNS answer set is accepted only when every returned address is public; mixed public/private answers fail closed.

## Mandatory integration requirements

The `SafeHttpFetcher` implements the application-layer connection path: it resolves A and AAAA records immediately before each request, rejects the entire answer set if any address is non-public, pins one validated address using cURL `CURLOPT_RESOLVE`, and retains the original hostname for TLS SNI and certificate verification. Redirects are manual, limited to five and restricted to the same HTTPS origin; each hop is resolved and pinned again. Proxies and automatic redirects are disabled, response bodies are bounded, and response headers are capped. This does not replace network egress controls: isolate workers and block metadata/private destinations at the firewall as a second independent layer.

Keep this policy conservative and review it against the current IANA IPv4 and IPv6 special-purpose registries before production use.


## Fetcher limits

- HTTPS on port 443 only; registered host plus validated relative path only.
- Same-origin redirects only, maximum five hops; cross-origin and downgrade redirects are rejected.
- DNS answer sets are capped at 32 addresses and every A/AAAA address must pass the public-address classifier.
- The selected address is pinned to the socket for each request while TLS verification remains bound to the source hostname.
- Connect timeout: 5 seconds; total request timeout: 20 seconds; response body limit: 10 MiB by default; response headers: 32 KiB.
- No environment proxy, automatic redirect, cookies or caller-provided absolute URL.
