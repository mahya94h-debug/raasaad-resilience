CREATE TABLE IF NOT EXISTS resilience_cdn_providers (
    provider_id VARCHAR(64) PRIMARY KEY,
    display_name VARCHAR(120) NOT NULL,
    adapter_version VARCHAR(40) NOT NULL,
    enabled SMALLINT NOT NULL DEFAULT 0 CHECK (enabled IN (0,1)),
    policy_revision VARCHAR(64) NOT NULL,
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);

CREATE TABLE IF NOT EXISTS resilience_cdn_artifacts (
    id VARCHAR(36) PRIMARY KEY,
    provider_id VARCHAR(64) NOT NULL REFERENCES resilience_cdn_providers(provider_id),
    namespace VARCHAR(200) NOT NULL DEFAULT '',
    package_name VARCHAR(240) NOT NULL,
    version VARCHAR(160) NOT NULL,
    path VARCHAR(1024) NOT NULL,
    immutable_ref VARCHAR(240) NOT NULL,
    source_uri VARCHAR(2048) NOT NULL,
    license_id VARCHAR(120),
    license_evidence_uri VARCHAR(2048),
    attribution_text VARCHAR(2000),
    redistribution_status VARCHAR(24) NOT NULL CHECK (redistribution_status IN ('pending','approved','denied','revoked')),
    state VARCHAR(32) NOT NULL CHECK (state IN ('discovered','eligible_pending_ingestion','ingesting','available_verified','quarantined','denied_rights','stale','withdrawn')),
    media_type VARCHAR(160),
    byte_size INTEGER CHECK (byte_size IS NULL OR byte_size > 0),
    sha256 VARCHAR(64),
    sri_sha256 VARCHAR(80),
    sri_sha384 VARCHAR(120),
    sri_sha512 VARCHAR(180),
    object_key VARCHAR(128),
    retrieved_at VARCHAR(40),
    verified_at VARCHAR(40),
    last_seen_upstream_at VARCHAR(40),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL,
    UNIQUE(provider_id, namespace, package_name, version, path),
    CHECK (sha256 IS NULL OR length(sha256) = 64),
    CHECK (object_key IS NULL OR (sha256 IS NOT NULL AND object_key = sha256)),
    CHECK (state != 'available_verified' OR (redistribution_status = 'approved' AND sha256 IS NOT NULL AND object_key = sha256 AND verified_at IS NOT NULL AND byte_size > 0 AND license_evidence_uri IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS resilience_cdn_artifacts_lookup_idx
    ON resilience_cdn_artifacts(provider_id, package_name, version, state);
CREATE INDEX IF NOT EXISTS resilience_cdn_artifacts_state_idx
    ON resilience_cdn_artifacts(state, updated_at);
CREATE INDEX IF NOT EXISTS resilience_cdn_artifacts_digest_idx
    ON resilience_cdn_artifacts(sha256);

CREATE TABLE IF NOT EXISTS resilience_cdn_provider_sync_state (
    provider_id VARCHAR(64) PRIMARY KEY REFERENCES resilience_cdn_providers(provider_id),
    cursor TEXT,
    etag VARCHAR(500),
    last_modified VARCHAR(120),
    last_success_at VARCHAR(40),
    last_error_code VARCHAR(100),
    updated_at VARCHAR(40) NOT NULL
);

CREATE TABLE IF NOT EXISTS resilience_cdn_ingestion_jobs (
    id VARCHAR(36) PRIMARY KEY,
    artifact_id VARCHAR(36) NOT NULL REFERENCES resilience_cdn_artifacts(id),
    idempotency_key VARCHAR(160) NOT NULL UNIQUE,
    status VARCHAR(16) NOT NULL CHECK (status IN ('pending','processing','done','failed','cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    available_at VARCHAR(40) NOT NULL,
    lease_until VARCHAR(40),
    lease_token VARCHAR(96),
    lease_owner VARCHAR(100),
    last_error_code VARCHAR(100),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_cdn_ingestion_claim_idx
    ON resilience_cdn_ingestion_jobs(status, available_at, created_at);
CREATE INDEX IF NOT EXISTS resilience_cdn_ingestion_artifact_idx
    ON resilience_cdn_ingestion_jobs(artifact_id, status);

CREATE TABLE IF NOT EXISTS resilience_cdn_audit_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    artifact_id VARCHAR(36),
    provider_id VARCHAR(64) NOT NULL,
    action VARCHAR(48) NOT NULL,
    actor_id VARCHAR(100) NOT NULL,
    reason VARCHAR(1000) NOT NULL,
    policy_revision VARCHAR(64) NOT NULL,
    metadata_json TEXT NOT NULL,
    created_at VARCHAR(40) NOT NULL,
    FOREIGN KEY (artifact_id) REFERENCES resilience_cdn_artifacts(id)
);
CREATE INDEX IF NOT EXISTS resilience_cdn_audit_artifact_idx
    ON resilience_cdn_audit_events(artifact_id, created_at);

INSERT OR IGNORE INTO resilience_cdn_providers
    (provider_id, display_name, adapter_version, enabled, policy_revision, created_at, updated_at)
VALUES
    ('cdnjs','cdnjs','1',0,'initial-review-required',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
    ('npm','npm Registry','1',0,'initial-review-required',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
    ('jsdelivr','jsDelivr','1',0,'initial-review-required',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
    ('unpkg','unpkg','1',0,'initial-review-required',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
    ('google-fonts','Google Fonts','1',0,'initial-review-required',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
    ('github-releases','GitHub Releases','1',0,'initial-review-required',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP);
