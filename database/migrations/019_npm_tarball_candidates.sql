CREATE TABLE IF NOT EXISTS resilience_npm_candidate_sync (
    package_name VARCHAR(214) PRIMARY KEY,
    last_change_seq VARCHAR(200) NOT NULL,
    metadata_sha256 VARCHAR(64) NOT NULL CHECK (length(metadata_sha256)=64),
    versions_considered INTEGER NOT NULL CHECK (versions_considered>=0 AND versions_considered<=25),
    candidates_created INTEGER NOT NULL CHECK (candidates_created>=0 AND candidates_created<=25),
    versions_skipped INTEGER NOT NULL CHECK (versions_skipped>=0),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_npm_candidate_sync_sha_idx
    ON resilience_npm_candidate_sync(metadata_sha256);
