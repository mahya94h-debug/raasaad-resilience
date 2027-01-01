CREATE TABLE resilience_library_files_v2 (
    id VARCHAR(36) PRIMARY KEY,
    item_id VARCHAR(36) NOT NULL REFERENCES resilience_library_items(id),
    sha256 VARCHAR(64) NOT NULL,
    byte_size INTEGER NOT NULL CHECK (byte_size > 0),
    media_type VARCHAR(120) NOT NULL CHECK (media_type IN ('application/pdf','application/epub+zip')),
    original_filename VARCHAR(200) NOT NULL,
    scan_status VARCHAR(24) NOT NULL CHECK (scan_status IN ('quarantined','infected','clean')),
    scanner_engine VARCHAR(80),
    scanner_version VARCHAR(80),
    scanned_at VARCHAR(40),
    created_at VARCHAR(40) NOT NULL
);
INSERT INTO resilience_library_files_v2
    (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,scanner_engine,scanner_version,scanned_at,created_at)
SELECT id,item_id,sha256,byte_size,media_type,original_filename,scan_status,scanner_engine,scanner_version,scanned_at,created_at
FROM resilience_library_files;
DROP TABLE resilience_library_files;
ALTER TABLE resilience_library_files_v2 RENAME TO resilience_library_files;
CREATE INDEX IF NOT EXISTS resilience_library_files_item_idx
    ON resilience_library_files(item_id, created_at);
CREATE INDEX IF NOT EXISTS resilience_library_files_scan_idx
    ON resilience_library_files(scan_status, created_at);
