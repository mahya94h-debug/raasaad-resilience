CREATE TABLE IF NOT EXISTS resilience_library_files (
    id VARCHAR(36) PRIMARY KEY,
    item_id VARCHAR(36) NOT NULL REFERENCES resilience_library_items(id),
    sha256 VARCHAR(64) NOT NULL,
    byte_size INTEGER NOT NULL CHECK (byte_size > 0),
    media_type VARCHAR(120) NOT NULL CHECK (media_type = 'application/pdf'),
    original_filename VARCHAR(200) NOT NULL,
    scan_status VARCHAR(24) NOT NULL CHECK (scan_status IN ('quarantined','infected','clean')),
    scanner_engine VARCHAR(80),
    scanner_version VARCHAR(80),
    scanned_at VARCHAR(40),
    created_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_library_files_item_idx
    ON resilience_library_files(item_id, created_at);
CREATE INDEX IF NOT EXISTS resilience_library_files_scan_idx
    ON resilience_library_files(scan_status, created_at);
