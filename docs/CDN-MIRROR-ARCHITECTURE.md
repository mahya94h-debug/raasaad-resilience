# RaaSaaD CDN & Package Mirror

Status: architecture baseline; implementation and production rollout are not yet approved.

## Product objective

Provide Iranian websites with a dependable domestic source for approved, version-pinned web dependencies when international connectivity is degraded or unavailable. The service is a mirror and distribution platform, not an unrestricted proxy and not a promise to mirror every URL on the public internet.

Primary public hostname proposal: `cdn.raasaad.ir` (DNS, TLS, capacity and ownership must be provisioned and verified before publication).

## User experience

A developer should be able to:

1. Search the RaaSaaD catalog for a library, package, version and file.
2. See availability, integrity, source, license/redistribution status and last verification.
3. Copy a stable, version-pinned RaaSaaD URL and HTML/import-map examples.
4. Follow a migration guide for replacing known external CDN URLs.
5. Check service status and measured catalog coverage.

The public developer guide must clearly distinguish **mirrored and verified** artifacts from **known but not yet mirrored** artifacts. Never imply that a dependency is available merely because its upstream package exists.

## Logical components

1. **Provider Catalog Connectors** — source-specific adapters for official catalogs/APIs; checkpointed pagination and conditional requests.
2. **Resolver** — accepts a provider identifier plus normalized package/version/path. It never accepts arbitrary absolute URLs from public callers.
3. **Policy & Rights Gate** — records source, license, attribution, redistribution permission, policy revision and review state.
4. **Ingestion Queue** — idempotent jobs with leases, bounded concurrency, retries, quotas and per-provider rate limits.
5. **Quarantine & Validation** — byte ceilings, content-type and file-signature checks, archive/path validation, malware scanning where applicable, and rejection of executable or malformed archives as policy dictates.
6. **Immutable Object Store** — SHA-256-addressed objects, atomic publication, immutable version manifests and provenance.
7. **Metadata Catalog** — package coordinates, files, source versions, hashes, SRI digests, MIME, size, license, timestamps and availability state.
8. **Distribution Edge** — read-only artifact delivery from local storage; no upstream fetch on the request path during outage.
9. **Developer Portal & API** — catalog search, availability, snippets, migration guidance, status and coverage metrics.
10. **Audit & Observability** — ingestion outcomes, integrity checks, cache hit/miss, bytes served, latency, errors, capacity and provider freshness.

## Stable URL model

Proposed immutable forms (final hostname and route contract are subject to API review):

- `https://cdn.raasaad.ir/npm/<package>@<exact-version>/<file>`
- `https://cdn.raasaad.ir/cdnjs/<library>/<exact-version>/<file>`
- `https://cdn.raasaad.ir/gh/<owner>/<repo>@<immutable-ref>/<file>`
- `https://cdn.raasaad.ir/fonts/<family>/<version>/<file>`

No floating `latest`, semver range, branch name or mutable tag in production URLs. A separate catalog resolver may help developers select an exact version, but served URLs must resolve to immutable manifests. Preserve package scope encoding and path semantics consistently.

## Coverage metrics

Do not publish a single misleading percentage. Publish at least:

- **Catalog coverage:** eligible upstream versions discovered and indexed / eligible versions discovered.
- **Artifact coverage:** eligible file bytes or files successfully mirrored / eligible files selected for the mirror policy.
- **Observed dependency coverage:** unique dependency coordinates observed in participating/consented sites that are locally available / all eligible observed coordinates.
- **Freshness:** catalog entries synchronized within their provider-specific freshness objective.
- **Integrity:** artifacts passing periodic SHA-256 verification / artifacts checked.

Each metric must expose its denominator, time window, provider scope and exclusions. Report storage size and counts separately. Coverage is not a claim that every internet CDN has been mirrored.

## Outage behavior

- Delivery must read only local verified objects and local metadata.
- No DNS/API/registry dependency on upstream providers in the artifact request path.
- All manifests, catalog indexes, signing/verification material and required runtime packages must themselves be backed up domestically.
- Upstream refresh is asynchronous and must never invalidate a previously verified immutable artifact.
- If an artifact is missing, return a clear local 404/503 response; do not silently proxy to the international origin.

## HTTP delivery contract

Before production, define and test: TLS, HTTP/2 and HTTP/3 where supported, GET/HEAD, byte ranges, correct MIME types, `X-Content-Type-Options: nosniff`, ETag, Last-Modified, immutable Cache-Control for exact versions, CORS policy, compression negotiation, conditional requests, access logs, rate limits and abuse response. Do not rewrite bytes in a way that invalidates SRI. Serve precomputed SRI values from the catalog.

## Security and abuse boundaries

- No public arbitrary-URL fetch endpoint and no open proxy.
- Provider hosts and redirect destinations are explicit allowlists; DNS answers and redirects are revalidated and pinned using the existing safe-fetcher model.
- Public users can read approved artifacts only. Ingestion credentials and operator actions are separate.
- Never execute package install scripts, build scripts, lifecycle hooks or downloaded JavaScript during ingestion.
- Archive extraction must be bounded and traversal-safe; prefer streaming validation and avoid extraction when possible.
- Apply per-provider, per-package, per-tenant and global storage/bandwidth quotas.
- Keep takedown, license revocation, malware quarantine and emergency denylist workflows.
- Record complete provenance and reproducible verification evidence.

## Initial provider scope

1. cdnjs official API/catalog.
2. npm registry metadata and tarballs, with jsDelivr metadata/file-list API as a discovery aid.
3. jsDelivr-supported npm and GitHub package coordinates where source terms permit.
4. Google Fonts catalog and font files only after per-family license/redistribution validation.
5. Additional registries/CDNs via separately reviewed adapters (for example unpkg as an npm-backed URL compatibility surface, and other package ecosystems).

A provider being technically fetchable does not establish redistribution permission. Every adapter has a documented policy and test fixture. Avoid mirroring transformed CDN output unless transformation inputs, output and license obligations are understood and reproducible.

## Delivery milestones

- M0: architecture, threat model, provider policy matrix, public URL/API contract.
- M1: metadata catalog and provider connector contracts; cdnjs and npm discovery, no public artifact serving.
- M2: bounded ingestion, quarantine, immutable object publication, manifest/SRI and reconciliation.
- M3: read-only local artifact serving and contract/integration tests.
- M4: developer portal, migration snippets, availability and coverage dashboard.
- M5: staged load, outage simulation, security review, storage/replication and operational readiness.
- M6: production rollout only after explicit approval and measured capacity.

This document describes a target. A checked milestone must correspond to merged code and passing CI; production readiness requires separate operational evidence.


## First private ingestion implementation

The initial cdnjs ingestion path is operator-rights-gated and one-shot. It downloads only an exact catalog artifact whose provider is enabled, whose redistribution status is approved and whose license evidence is present. It applies a 10 MiB hard ceiling, a conservative static-file extension/MIME allowlist, upstream SRI verification when supplied, fail-closed ClamAV scanning, and private SHA-256 content-addressed storage. It records the verified digest, byte size, MIME, SRI and audit event before marking the artifact available_verified.

The object store and quarantine must be outside every web document root. This command does not expose a public serving endpoint and does not create a scheduled worker. Scanner outages fail closed and remain retryable; detected malware or integrity/type violations quarantine the artifact. Public delivery remains a separate release gate.


## Portability and exit

The mirror must remain optional and replaceable. Public reads will use open, documented HTTP interfaces without mandatory accounts or proprietary SDKs. Exact version URLs and upstream integrity values remain visible. A migration must preserve lockfiles and include a tested rollback mapping to the original provider or another mirror. Catalog metadata, provenance, notices, digests and raw verified bytes must be exportable in documented formats so another operator can independently host the same content. No hidden origin fallback, exclusive DNS control or silent artifact mutation is permitted. See [Portability and exit guarantees](PORTABILITY-AND-EXIT.md).
