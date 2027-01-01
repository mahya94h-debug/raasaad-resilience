# Initial threat model — public archive MVP

## Scope and trust boundaries

The first MVP captures only public pages from explicitly registered and approved source hosts. RaaSaaD is the user-facing application. The resilience control plane accepts authenticated service-to-service requests; capture workers run in a separate, restricted network segment. GitHub is not a runtime dependency.

## Assets

- Source authorization, rights basis and crawl policy.
- Capture payloads, provenance, SHA-256 integrity values and retention metadata.
- Service credentials, signing material and audit events.
- Availability and isolation of the metadata database and object storage.

## Principal threats and mandatory controls

| Threat | Required control before production |
|---|---|
| SSRF, DNS rebinding, redirect to private networks | Classify every A/AAAA answer with the public-address policy; pin a validated address to the socket while preserving TLS SNI; revalidate every same-origin redirect and connection target; disable proxies and automatic redirects; bound time and response size; restrict egress at network layer. The safe client is implemented, but network egress isolation remains mandatory. |
| Arbitrary URL abuse | API accepts a registered source ID plus a relative path, never a caller-supplied absolute URL. Resolve the final URL from the approved source record. |
| Robots/policy bypass | Fetch robots policy, enforce source-specific rate and path rules, record policy version and decision. |
| Credential theft/replay | Opaque scoped service credentials, rotation, short-lived worker leases, TLS, constant-time verification and audit. |
| Resource exhaustion/archive bombs | Response size, decompression ratio, time, redirect, MIME and per-source concurrency limits; bounded queues and quotas. |
| Poisoned or malicious content | Quarantine untrusted bytes; malware scanning and safe content serving; never execute captured content. |
| Cross-tenant or private-data exposure | Tenant-scoped site claims, capture creation and capture reads; separate data classes and authorization paths; private backup objects are never public-indexed or served by archive endpoints. |
| Silent corruption or deletion | SHA-256 manifest, versioned/object-lock storage where supported, independent backup and periodic restore drills. |

## API contract invariants

- Capture creation references an existing source and a relative path only.
- Requests are authenticated; capture creation is idempotent.
- Tenant-owned sources require the matching tenant ID on capture creation and tenant-scoped status reads.
- Domain ownership requires the exact unexpired DNS TXT challenge; verification alone does not approve archival.
- Source records include an explicit rights basis and policy version.
- Readiness fails closed when mandatory dependencies are unavailable.
- Health endpoints disclose no secrets, hostnames, credentials or customer data.

## Release blockers

No public endpoint or customer backup may be enabled until authentication/authorization, SSRF protections at both application and network layers, tenant isolation, object encryption, malware scanning, retention/deletion, audit logging, rate limits, restore tests and incident procedures have passing tests and an operational owner.