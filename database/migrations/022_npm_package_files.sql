CREATE TABLE IF NOT EXISTS resilience_npm_package_files (
    id VARCHAR(36) PRIMARY KEY,
    parent_artifact_id VARCHAR(36) NOT NULL REFERENCES resilience_cdn_artifacts(id) ON DELETE CASCADE,
    package_name VARCHAR(214) NOT NULL,
    version VARCHAR(160) NOT NULL,
    file_path VARCHAR(1024) NOT NULL,
    sha256 VARCHAR(64) NOT NULL CHECK (length(sha256)=64),
    object_key VARCHAR(64) NOT NULL CHECK (length(object_key)=64),
    byte_size INTEGER NOT NULL CHECK (byte_size >= 0 AND byte_size <= 26214400),
    media_type VARCHAR(128) NOT NULL,
    sri_sha256 TEXT NOT NULL,
    sri_sha384 TEXT NOT NULL,
    sri_sha512 TEXT NOT NULL,
    scan_engine VARCHAR(100) NOT NULL,
    scan_version VARCHAR(100) NOT NULL,
    redistribution_status VARCHAR(16) NOT NULL DEFAULT 'pending'
      CHECK (redistribution_status IN ('pending','approved','denied','revoked')),
    state VARCHAR(32) NOT NULL DEFAULT 'pending_rights_review'
      CHECK (state IN ('pending_rights_review','available_verified','denied_rights','quarantined','stale')),
    license_id VARCHAR(80),
    license_evidence_uri TEXT,
    attribution_text TEXT,
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL,
    UNIQUE(parent_artifact_id,file_path)
);
CREATE INDEX IF NOT EXISTS resilience_npm_package_files_lookup_idx
    ON resilience_npm_package_files(package_name,version,state,redistribution_status);
CREATE INDEX IF NOT EXISTS resilience_npm_package_files_parent_idx
    ON resilience_npm_package_files(parent_artifact_id,created_at);

CREATE TABLE IF NOT EXISTS resilience_npm_package_extraction_runs (
    parent_artifact_id VARCHAR(36) PRIMARY KEY REFERENCES resilience_cdn_artifacts(id) ON DELETE CASCADE,
    status VARCHAR(16) NOT NULL CHECK (status IN ('processing','completed','quota_reached','failed','cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0 AND attempts <= 5),
    files_seen INTEGER NOT NULL DEFAULT 0 CHECK (files_seen >= 0),
    files_stored INTEGER NOT NULL DEFAULT 0 CHECK (files_stored >= 0),
    files_skipped INTEGER NOT NULL DEFAULT 0 CHECK (files_skipped >= 0),
    bytes_stored INTEGER NOT NULL DEFAULT 0 CHECK (bytes_stored >= 0),
    error_code VARCHAR(100),
    started_at VARCHAR(40) NOT NULL,
    completed_at VARCHAR(40),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
