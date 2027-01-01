# jsDelivr metadata discovery adapter

RaaSaaD now has a bounded, read-only adapter for the official jsDelivr Data API. It supports exact npm package versions (including scoped packages), npm JS/CSS entrypoints, and exact GitHub repository refs. It does not fetch package bytes or grant redistribution rights.

## Supported lookups

- npm: `/v1/packages/npm/{package}@{version}?structure=flat`
- scoped npm: `/v1/packages/npm/@{scope}/{package}@{version}?structure=flat`
- npm entrypoints: corresponding `/entrypoints` route
- GitHub: `/v1/packages/gh/{owner}/{repo}@{version}?structure=flat`

The connector validates the returned package identity and exact version/ref, every file path, every base64 SHA-256 file hash, duplicate paths, entry count and total declared bytes. It cross-checks any reported default and JS/CSS entrypoints against the exact file manifest. All API requests use the DNS-pinned HTTPS fetcher and a project-identifying User-Agent.

## Important boundaries

- jsDelivr has no package-search endpoint. It is not a global catalog crawler. RaaSaaD must obtain package identifiers from npm replication, observed site dependencies or explicit operator input, then query jsDelivr for metadata.
- The API's current file-list limits are 100 MB for npm packages and 50 MB for GitHub packages. RaaSaaD applies matching hard ceilings and a 20,000-file manifest cap. Larger packages require another canonical source adapter; the limits must not be bypassed.
- The API asks sustained users at 100+ requests per minute to contact jsDelivr. RaaSaaD's future scheduler must stay below that threshold until coordination is completed.
- jsDelivr usage statistics have a delay and are global CDN signals, not evidence of Iranian website dependency demand. They may inform prioritization but cannot be used as local coverage denominators.
- File hashes supplied by jsDelivr are metadata claims. Before any artifact becomes serveable, RaaSaaD must download from an approved canonical source, verify the bytes against the SHA-256 value and any upstream SRI, complete rights review and malware scanning, and store the bytes privately.
- GitHub tag names are not inherently immutable. A future GitHub-backed ingestion path must resolve a tag/ref to a commit SHA and pin the source before download.
- No jsDelivr package is auto-approved, downloaded, or publicly served by this adapter.

## Durable synchronization

The adapter is now connected to a durable, leased metadata queue driven by exact npm tarball candidates already discovered from npm replication and packuments. It stores file manifests, hashes, sizes and entrypoint hints without changing rights status. See [the sync worker operations guide](JSDELIVR-METADATA-SYNC.md).

The next stage is dependency-graph closure and static-file extraction from approved, verified npm tarballs. Any such extraction must preserve path safety and package identity, never execute package code, and remain gated by operator-approved rights.
