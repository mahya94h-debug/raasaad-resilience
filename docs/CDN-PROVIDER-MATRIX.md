# CDN and package provider policy matrix

This is an initial engineering inventory, not blanket permission to copy or redistribute content. Each provider adapter must record the applicable terms, source attribution, license evidence, rate limits and allowed artifact classes before ingestion is enabled.

| Provider / ecosystem | Discovery mechanism | Candidate content | Initial policy |
|---|---|---|---|
| cdnjs | Official `api.cdnjs.com` full catalog and version endpoints | Curated JS, CSS and fonts | Catalog discovery, exact-version delivery and operator-approved queued ingestion implemented; provider remains disabled pending staging/release gates |
| npm | Official replication feed plus exact packuments and tarball metadata | Exact package versions and `.tgz` tarballs | Resumable discovery, rights-pending candidates, streaming transfer, archive validation, SRI/ClamAV ingestion path, local read-only npm registry, availability API and lockfile migration tool implemented. Ingestion is operator-approved; provider remains disabled until rollout gates pass |
| jsDelivr | Official `data.jsdelivr.com` exact-version npm/GitHub metadata, flat file manifests and npm entrypoints | Selected npm package JS/CSS/fonts/images/WASM/JSON static assets | Durable metadata queue/snapshots, bounded static-asset candidate sync, SHA-256 verification, local scoped delivery, provider-specific catalog search and shared operator-approved ingestion queue implemented. GitHub `/gh/` metadata discovery exists; local GitHub delivery remains open. Provider disabled pending rollout gates |
| unpkg | npm-backed package/version/file URLs | npm package files | Compatibility mapping to npm coordinates; do not create a second unbounded source crawler |
| Google Fonts | Official CSS2 API for explicitly requested families/weights | CSS font-face descriptors, unicode ranges and exact WOFF2 URLs | Bounded CSS2 connector implemented; no full catalog sync without an operator API key, no binary download or auto-approval; family-level license review required |
| GitHub Releases | GitHub API/release metadata | Explicit release assets and source archives | Per-repository allowlist and license review; immutable release/tag commit resolution |
| Other public CDNs | Official provider APIs or documented catalogs | Provider-specific | Add only after legal, security, technical and operational review |

## Provider adapter requirements

Every adapter must implement:

- Stable provider ID and canonical coordinate grammar.
- Official discovery endpoint(s), pagination/checkpoint strategy and conditional synchronization where supported.
- Per-host rate/concurrency limits and retry/backoff rules.
- Exact immutable version/ref resolution; reject floating aliases for artifact publication.
- Source URL construction from trusted provider metadata, not caller-supplied URLs.
- Redirect allowlist and DNS-pinned safe transport.
- License/redistribution policy mapping with fail-closed behavior when evidence is absent or ambiguous.
- Provenance fields: provider, canonical source URL, package, exact version, file path, upstream digest when supplied, retrieval time and policy revision.
- Deterministic fixtures and tests for malformed metadata, pagination, redirects, oversized artifacts and denied licenses.

## License and rights rules

- An open-source package's license does not automatically grant permission to mirror every third-party asset bundled with it.
- A missing, ambiguous or custom license is not treated as permissive.
- Preserve license files, notices and attribution requirements with the artifact manifest.
- Respect provider terms, API terms, robots/access restrictions and takedown notices.
- Keep proprietary, paid, access-controlled or otherwise restricted assets out unless explicit authorization covers redistribution.
- Google Fonts must be evaluated by the individual font license; the existence of a font in a public API is not itself a redistribution decision.

## Primary references

- cdnjs API: https://cdnjs.com/api
- cdnjs project and package curation: https://cdnjs.com/about
- jsDelivr API project: https://github.com/jsdelivr/data.jsdelivr.com
- jsDelivr usage and URL model: https://www.jsdelivr.com/
- npm package metadata response: https://github.com/npm/registry/blob/main/docs/responses/package-metadata.md
- npm registry API docs: https://api-docs.npmjs.com/
- Google Fonts production guidance: https://googlefonts.github.io/gf-guide/production
- Google Fonts technical considerations: https://developers.google.com/fonts/docs/technical_considerations
