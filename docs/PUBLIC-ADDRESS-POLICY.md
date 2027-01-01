# Public IP address policy

This module classifies literal IPv4 and IPv6 addresses before a future fetch worker connects to them.

## Rules

- Accept only globally routable address space.
- Reject private, loopback, link-local, shared-address, documentation, benchmarking, multicast, reserved and special-purpose ranges.
- IPv6 is allow-listed to global unicast space and then excludes special-purpose/documentation ranges.
- Reject IPv4-mapped IPv6, scoped IPv6 literals and malformed addresses.
- A DNS answer set is accepted only when every returned address is public; mixed public/private answers fail closed.

## Mandatory integration requirements

This is a pure address classifier, not an SSRF-safe HTTP client or DNS resolver. A fetcher must resolve the hostname immediately before connection, validate every A and AAAA answer with this policy, pin the selected validated address to the actual socket connection, preserve the original hostname for TLS SNI and certificate verification, and repeat validation for every redirect and every new connection. It must also block metadata destinations at the network egress layer. DNS validation followed by a second independent lookup at connect time is vulnerable to rebinding and is not sufficient.

Keep this policy conservative and review it against the current IANA IPv4 and IPv6 special-purpose registries before production use.
