# Digital library catalog ingestion

## Scope

The first digital-library slice is a private, metadata-only intake API. It does not download, store, index, preview or serve book/document files. End users will discover approved material through RaaSaaD, not GitHub or this internal control-plane API.

## Provider allowlist

Set `RESILIENCE_LIBRARY_PROVIDERS` to a comma-separated allowlist of connector identifiers, for example:

```sh
RESILIENCE_LIBRARY_PROVIDERS=openlibrary,crossref
```

The default is empty (fail closed). This setting does not itself fetch data from a provider; a separately implemented connector must retrieve provider metadata and submit normalized records to the internal API. Do not treat provider metadata as proof of publication rights.

## Ingestion

`POST /v1/library/catalog-items` requires the service bearer credential and accepts only a strict JSON metadata object:

- Provider identifier and stable provider-specific external ID.
- Title, optional subtitle/description, creators, subjects, language and publication year.
- Optional ISBN-10, ISBN-13 and DOI; ISBN checksums and DOI syntax are validated.
- Rights basis: `public_domain`, `open_license` or `explicit_authorization`.
- Rights evidence text, HTTPS source provenance URL and optional HTTPS rights evidence URL.
- For `open_license`, a license ID from the explicit allowlist: CC0-1.0, CC-BY-4.0, CC-BY-SA-4.0, PDDL-1.0, ODC-BY-1.0 or ODbL-1.0.
- For `explicit_authorization`, a rights evidence URL is mandatory.

HTTP URLs, non-HTTPS provenance, URL credentials, non-default ports, fragments, unapproved providers, unknown licenses, invalid identifiers and unknown payload fields are rejected. The endpoint accepts metadata only; it has no file, binary, arbitrary content URL or remote-fetch field.

## Idempotency and review

The stable key is `provider + externalId`. A canonical normalized metadata representation is SHA-256 fingerprinted. Repeated identical submissions return the existing record. A changed record is updated and returned to `pending_review`; a previously approved or rejected record cannot silently retain its old decision after provider metadata changes.

New records always enter `pending_review`. A separate `RESILIENCE_OPERATOR_TOKEN` is required to inspect `GET /v1/operator/library/review-queue` and decide `POST /v1/operator/library/catalog-items/{itemId}/decision`. Only approve/reject decisions are accepted, each with a meaningful reason and an audit event. The service credential cannot perform operator review.

An approval is an internal metadata review decision, not a legal opinion or automatic permission to redistribute a file. Reviewers must verify the license/rights evidence and provenance for the specific edition and file before any binary ingestion is authorized.

## Storage and privacy boundary

The catalog stores bibliographic metadata, provider identity, rights evidence, source URLs, identifiers, review state and metadata digest. It does not store book bytes, private credentials, provider API keys or personal reader data. No public catalog listing or content-serving endpoint is added by this change.

## Controlled PDF intake foundation

A private PDF intake service is implemented for approved catalog records. It accepts only `.pdf` names and `application/pdf`, enforces a configurable byte ceiling (25 MiB by default, hard-capped at 100 MiB), checks the PDF header and terminal marker, writes the upload to a mode-0700 quarantine directory, and records scan state. Only a scanner result explicitly marked `clean` with engine/version evidence permits copying the bytes into the private content-addressed object store. An infected result remains quarantined and is recorded as infected; scanner errors or unavailable scanners fail closed and leave the file quarantined. `ClamAvScanner` implements clamd `INSTREAM` over a configured Unix/TCP socket with bounded timeouts.

This is an internal library primitive, not an upload API or public serving endpoint. A clean scan does not establish copyright permission, document safety, or permission to serve. Objects remain private; PDF parsing, active-content sanitization, EPUB/ZIP intake, OCR, extraction, public access, takedown and retention remain separate gates. Production must provision and monitor ClamAV and configure its socket before enabling any worker that invokes this service.

## EPUB container validation foundation

A bounded, non-extracting EPUB validator now checks ZIP readability, the required first uncompressed `mimetype` entry, member count, per-member and aggregate expanded-size ceilings, compression ratios, duplicate/case-colliding names, traversal/absolute/ambiguous paths, and Unix symbolic links. It parses `META-INF/container.xml` with network access disabled and rejects DTD/entity declarations, then checks the referenced package document for the required package/metadata/manifest/spine structure. No archive member is extracted to the filesystem.

This is structural container validation only. It is not malware scanning, active-content sanitization, EPUB rendering, rights approval, or permission to serve. The EPUB still needs the scanner gate and a separate safe-content policy before private publication or any user access.

## EPUB quarantine and scan intake

EPUB files now pass through the same trust boundary as PDFs: the catalog item must be operator-approved, the upload is streamed into a private mode-0700 quarantine directory under a configurable byte limit, the ZIP/EPUB container validator runs without extracting members, and the injected malware scanner must return an explicit clean verdict with engine/version evidence before the object is stored in the private content-addressed store. Infected files remain quarantined and are recorded as infected; scanner errors fail closed. The file registry now supports both PDF and EPUB media types while preserving existing PDF records.

This remains an internal service, not a public upload or serving API. Structural validation and malware scanning do not sanitize every EPUB script or external reference and do not prove redistribution rights. No EPUB content is extracted, rendered, indexed or exposed to readers by this milestone.

## Bounded EPUB text extraction

A bounded XHTML-to-plain-text extractor now operates directly on validated EPUB ZIP members without extracting files to disk. It revalidates the container, caps document count, per-document bytes and total extracted characters, disables network/entity resolution, requires a well-formed XHTML body, and omits active or non-reading elements such as scripts, styles, embedded objects, forms, media and SVG from the extracted text. Output retains each source member path for provenance.

This produces plain text only; it is not EPUB rendering, a full sanitizer, OCR, language detection, persistent text storage, or a search index. Only files that have passed rights review, quarantine validation and malware scanning should reach this extractor in a production worker.

## Durable extracted text and search outbox

A versioned EPUB text-persistence service now accepts only file records whose catalog item remains operator-approved, whose media type is EPUB, whose malware scan status is clean, and whose content-addressed object passes SHA-256 verification. It stages a private verified copy, runs the bounded XHTML extractor, and atomically persists per-member plain-text documents with source path, ordinal, extractor version, character count, script hint and content digest.

The service also writes a transactional indexing outbox event keyed by document and payload digest. Repeated extraction is idempotent: unchanged text does not create duplicate documents or indexing events, while changed text produces a new payload event. Script hints distinguish Arabic-script, Latin-script, mixed and other text; they are not represented as language identification. No public text endpoint or search index writer is enabled by this milestone.

PDF text extraction remains a separate task: it requires a sandboxed parser worker with CPU, memory, wall-clock and output ceilings before PDF-derived text can enter the same persistence pipeline. The outbox is deliberately decoupled from OpenSearch so indexing can be retried and reconciled without losing the canonical extracted text.

## Search-index publication worker

A one-shot library index worker claims indexing outbox events with per-event lease tokens, bounded leases and capped exponential retry. It rechecks current catalog approval, clean scan state, EPUB media type, source object integrity and extracted-text SHA-256 immediately before publishing. Superseded payload events are acknowledged without indexing stale text. A worker whose lease was replaced cannot acknowledge the event; a retry safely overwrites the same deterministic OpenSearch document ID.

The OpenSearch adapter requires HTTPS, a readable CA certificate, peer and hostname verification, bounded timeouts and explicit indexer credentials. It creates a versioned private index with strict mappings and uses the bulk API. Per-item failures are retried; retry exhaustion is recorded as failed. Outbox completion and the local indexed state are committed atomically after a successful remote acknowledgement.

The worker is intentionally one-shot and is not installed or enabled by this repository change. Operators must separately provision a least-privilege database identity, OpenSearch role limited to the designated library index, network egress rules, CA trust and monitoring. No reader-facing query API or original-file serving endpoint is included. The current implementation indexes EPUB-derived text only; PDF/OCR and language identification remain separate work.

## Rights revocation and index deletion

Rejecting a catalog item, or changing metadata on a previously reviewed item, atomically queues a separate index-purge tombstone for every extracted text document. The purge queue is independent of the indexing outbox, has its own lease tokens, bounded retries and terminal failure state, and uses idempotent per-document OpenSearch deletion. Re-approval cancels not-yet-started purge events and requeues the canonical text digests for indexing. If approval changes while a remote delete is in flight, the purge worker rechecks the catalog state and requeues the document so the index converges to the newly approved state.

Run the purge worker separately with `php bin/purge-library-index-once.php` using the dedicated indexer environment. It never runs migrations or enables itself. Monitor pending/failed purge events; a failed deletion must be treated as an unresolved rights-removal incident, not silently ignored. This is an internal index-maintenance mechanism only: no public search endpoint or reader-facing content route is introduced. Original binary objects and extracted text are retained privately pending a separately approved retention/deletion policy; index deletion alone is not full data erasure.

## Sandboxed PDF text extraction

PDFs that passed rights approval, quarantine validation and malware scanning can now be processed by a dedicated Poppler text-extraction stage. The worker verifies the content-addressed object before copying it into a private mode-0600 workspace, invokes `pdftotext` through an argument-array process call (never a shell), and runs it under `prlimit` CPU, address-space, file-size, process-count and descriptor ceilings. Wall-clock time, parser stdout, page count, per-page characters and total extracted characters are independently bounded. Output is split into page-level text documents with stable page provenance and the same SHA-256/outbox persistence contract as EPUB.

The systemd template runs under a separate non-login identity, with `PrivateNetwork=yes`, a read-only object store, a private writable workspace, cgroup memory/CPU/task limits, and a hard runtime ceiling. The one-shot command rechecks current rights and clean scan status after parsing and before committing extracted text. It does not expose PDF bytes or text. PDFs without an extractable text layer fail with an explicit OCR-required result; OCR is not silently attempted.

Install Poppler utilities and util-linux on the isolated staging host, apply migrations separately, provision the dedicated PDF environment and identity, then invoke a reviewed file UUID using `systemctl start 'raasaad-resilience-pdf-extractor@FILE_UUID.service'`. This template is not enabled by default and no production host is changed by the repository commit.

## Sandboxed OCR fallback for image-only PDFs

Image-only PDFs can be processed through a separate, explicitly invoked OCR stage. The worker first probes with bounded `pdftotext` and refuses PDFs that already contain a searchable text layer, then obtains a bounded page count using `pdfinfo` and rasterizes one page at a time with `pdftoppm` to a PNG whose file size and pixel dimensions are checked, then runs Tesseract with a fixed, preinstalled language allowlist (default `fas+eng`). Every subprocess uses the shared shell-free `SandboxedProcessRunner` with `prlimit` CPU, address-space, file-size, process-count and descriptor ceilings, stdout caps and per-command wall-clock limits. The OCR pipeline also caps total pages, per-page/total characters and total elapsed time. Temporary page images are deleted after each page.

OCR language packs are never downloaded at runtime. Install and verify the required Tesseract language data before invoking the worker; a missing pack or parser failure stops the job rather than silently switching languages. OCR output uses the same page provenance, content hashes, rights/scan rechecks and transactional indexing outbox as text-layer PDF extraction. Its extractor version includes the selected language set, so changing languages produces a separately versioned extraction.

Invoke OCR only for reviewed image-only PDFs using `systemctl start 'raasaad-resilience-pdf-ocr@FILE_UUID.service'`. The unit has a separate non-login identity, `PrivateNetwork=yes`, a read-only object store, private temporary workspace and stricter cgroup/runtime limits. OCR is a separate manual stage; it is not automatically run on every PDF and does not expose source files or text to readers.

## OpenSearch index reconciliation

A resumable reconciliation worker compares canonical database text state with OpenSearch using bounded multi-get batches. A durable cursor and global lease prevent concurrent scans from skipping or duplicating a range. Missing or digest-mismatched documents are requeued; pending documents whose outbox event was lost or incorrectly marked done are repaired; terminal failures are reported for operator attention. Documents whose catalog approval, malware-clean state or supported media type no longer qualifies receive a separate purge tombstone.

Run `php bin/reconcile-library-index-once.php` with the dedicated reconciler environment after applying migration 015. Each invocation processes at most the configured batch size and prints the next cursor and completion state. Schedule repeated invocations through an external scheduler until `complete=true`; the cursor persists across runs. The command never applies migrations, serves reader queries, or changes original private objects. A failed run releases its lease but preserves the previous cursor so the same range can be retried safely.

Reconciliation is a consistency repair, not a substitute for the indexing worker or rights-purge worker. Monitor terminal failures and pending purge events; do not make the reader-facing search API public until reconciliation, takedown, retention and authorization controls have passed staging review.

## Remaining library work

1. Implement bounded, provider-specific Open Library and Crossref connector adapters with retry/backoff, rate limits and provenance preservation.
2. Add file acquisition only for approved records and authorized/open editions.
3. Validate file signatures, MIME type, size, archive expansion and document structure; quarantine untrusted files and scan them before extraction or indexing.
4. Add safe PDF/EPUB parsing, OCR/text extraction, language detection and normalized full-text metadata.
5. Add tenant/user-facing search and rights-aware display through RaaSaaD.
6. Implement takedown, license re-evaluation, retention and deletion workflows.

Do not expose original files or extracted text until malware scanning, authorization, takedown and safe-serving controls have been implemented and reviewed.
