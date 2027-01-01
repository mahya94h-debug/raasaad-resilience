CREATE TABLE IF NOT EXISTS resilience_library_items (
    id VARCHAR(36) PRIMARY KEY,
    provider VARCHAR(64) NOT NULL,
    external_id VARCHAR(200) NOT NULL,
    title VARCHAR(500) NOT NULL,
    subtitle VARCHAR(500),
    description TEXT,
    creators_json TEXT NOT NULL,
    subjects_json TEXT NOT NULL,
    language VARCHAR(35),
    publication_year INTEGER,
    isbn10 VARCHAR(10),
    isbn13 VARCHAR(13),
    doi VARCHAR(255),
    rights_basis VARCHAR(32) NOT NULL CHECK (rights_basis IN ('public_domain','open_license','explicit_authorization')),
    license_id VARCHAR(64),
    rights_evidence VARCHAR(2000) NOT NULL,
    source_url VARCHAR(2048) NOT NULL,
    rights_url VARCHAR(2048),
    metadata_sha256 VARCHAR(64) NOT NULL,
    status VARCHAR(24) NOT NULL CHECK (status IN ('pending_review','approved','rejected')),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL,
    reviewed_at VARCHAR(40),
    UNIQUE(provider, external_id)
);
CREATE INDEX IF NOT EXISTS resilience_library_review_idx
    ON resilience_library_items(status, created_at);
CREATE INDEX IF NOT EXISTS resilience_library_isbn13_idx
    ON resilience_library_items(isbn13);
CREATE INDEX IF NOT EXISTS resilience_library_doi_idx
    ON resilience_library_items(doi);

CREATE TABLE IF NOT EXISTS resilience_library_review_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    item_id VARCHAR(36) NOT NULL REFERENCES resilience_library_items(id),
    from_status VARCHAR(24) NOT NULL,
    to_status VARCHAR(24) NOT NULL,
    action VARCHAR(32) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    operator_id VARCHAR(80) NOT NULL,
    created_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_library_review_events_item_idx
    ON resilience_library_review_events(item_id, created_at);
