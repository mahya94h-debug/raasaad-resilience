# Architecture

## Product boundary

RaaSaaD Resilience is a separate platform integrated with RaaSaaD Search and Crawler through versioned internal APIs and asynchronous events. It must not couple its storage lifecycle to the search engine's primary database or OpenSearch cluster.

## Logical services

1. **Control Plane:** tenant/site enrollment, policies, quotas, jobs, audit and operator console.
2. **Capture Workers:** policy-aware public-page capture; no arbitrary unrestricted URL fetching.
3. **Library Ingestion:** authorized catalog connectors, metadata normalization, file validation, OCR and extraction.
4. **Backup Agents/API:** owner-authorized export from participating sites; scoped credentials and explicit schedules.
5. **Object Storage:** immutable/versioned objects, checksums, encryption and lifecycle policies.
6. **Metadata Database:** source records, capture manifests, ownership, retention and job state.
7. **Search Adapter:** indexes only approved public metadata/content; private backup data is excluded by design.
8. **Recovery Service:** integrity checks, restore plans, approvals and auditable execution.
9. **Distribution Layer:** replicas and caches for approved public artifacts.

## Data classes

- **PUBLIC_ARCHIVE:** publicly accessible content captured under source policy and applicable rights.
- **OPEN_LIBRARY:** public-domain, openly licensed, or explicitly authorized publications.
- **PRIVATE_BACKUP:** customer-owned data, encrypted and tenant-isolated; never public-indexed.
- **SYSTEM_METADATA:** operational metadata, audit records and manifests; secrets are stored separately.

## Resilience requirements

- Jobs are idempotent, resumable and retry-safe.
- Every artifact has a cryptographic checksum and provenance manifest.
- Replication spans independent failure domains; replication is not considered backup unless deletion/corruption protections exist.
- Recovery must work from documented offline recovery material without GitHub or external package registries.
- Application deployment, object storage and metadata database are independently recoverable.
- Define and test RPO/RTO per service before production launch.

## Initial integration

RaaSaaD Search may consume approved archive/library records through an internal API or event stream. RaaSaaD Crawler may supply discovery candidates, but Resilience applies its own capture policy, rights checks, quotas and safety controls. Neither integration grants permission to archive private or restricted content.

## Deployment strategy

Start with local development and isolated staging. Production topology must use independent storage and backup locations, managed secrets, monitoring, TLS, access controls and restore drills. Do not deploy to the existing RaaSaaD production host until capacity, threat model, data residency, operational ownership and rollback plans are reviewed.


## Implemented prototype versus target architecture

The current repository implements the internal source/capture control plane, one-shot public capture worker, robots policy ingestion/refresh, pinned HTTPS fetcher, private content-addressed WARC response storage, integrity audit, WARC verifier, CDXJ index rebuild and private single-object restore drill. Hardened systemd templates are prepared but not installed.

The following logical services remain target architecture rather than delivered product capabilities: open-library ingestion, owner-authorized website backup agents, malware scanning/quarantine, tenant-aware archive serving, retention/takedown workflow, full website/database recovery, independent replication and public RaaSaaD user-facing integration. No production topology or RPO/RTO has been approved.
