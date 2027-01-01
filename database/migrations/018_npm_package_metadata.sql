ALTER TABLE resilience_npm_change_queue
    ADD COLUMN metadata_error_code VARCHAR(100);

CREATE TABLE IF NOT EXISTS resilience_npm_package_metadata (
    package_name VARCHAR(214) PRIMARY KEY,
    last_change_seq VARCHAR(200) NOT NULL,
    modified_at VARCHAR(40),
    latest_version VARCHAR(160),
    version_count INTEGER NOT NULL CHECK (version_count > 0 AND version_count <= 20000),
    payload_sha256 VARCHAR(64) NOT NULL CHECK (length(payload_sha256) = 64),
    metadata_json TEXT NOT NULL,
    fetched_at VARCHAR(40) NOT NULL,
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_npm_package_metadata_latest_idx
    ON resilience_npm_package_metadata(latest_version, fetched_at);
