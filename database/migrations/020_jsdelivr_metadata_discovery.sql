CREATE TABLE IF NOT EXISTS resilience_jsdelivr_metadata_queue (
    artifact_id VARCHAR(36) PRIMARY KEY REFERENCES resilience_cdn_artifacts(id) ON DELETE CASCADE,
    package_name VARCHAR(214) NOT NULL,
    version VARCHAR(160) NOT NULL,
    status VARCHAR(16) NOT NULL CHECK (status IN ('pending','processing','fetched','unsupported','failed','cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0 AND attempts <= 5),
    available_at VARCHAR(40) NOT NULL,
    lease_until VARCHAR(40),
    lease_token VARCHAR(96),
    last_error_code VARCHAR(100),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_jsdelivr_metadata_claim_idx
    ON resilience_jsdelivr_metadata_queue(status, available_at, created_at);
CREATE INDEX IF NOT EXISTS resilience_jsdelivr_metadata_package_idx
    ON resilience_jsdelivr_metadata_queue(package_name, version);

CREATE TABLE IF NOT EXISTS resilience_jsdelivr_package_metadata (
    artifact_id VARCHAR(36) PRIMARY KEY REFERENCES resilience_cdn_artifacts(id) ON DELETE CASCADE,
    package_name VARCHAR(214) NOT NULL,
    version VARCHAR(160) NOT NULL,
    file_count INTEGER NOT NULL CHECK (file_count >= 0 AND file_count <= 20000),
    total_bytes INTEGER NOT NULL CHECK (total_bytes >= 0 AND total_bytes <= 104857600),
    default_path VARCHAR(1024),
    metadata_sha256 VARCHAR(64) NOT NULL CHECK (length(metadata_sha256)=64),
    metadata_json TEXT NOT NULL,
    fetched_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL,
    UNIQUE(package_name, version)
);
CREATE INDEX IF NOT EXISTS resilience_jsdelivr_metadata_package_idx
    ON resilience_jsdelivr_package_metadata(package_name, version);
