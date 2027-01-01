CREATE TABLE IF NOT EXISTS resilience_library_text_documents (
    id VARCHAR(36) PRIMARY KEY,
    file_id VARCHAR(36) NOT NULL REFERENCES resilience_library_files(id),
    extractor_version VARCHAR(64) NOT NULL,
    source_path VARCHAR(1024) NOT NULL,
    ordinal INTEGER NOT NULL CHECK (ordinal >= 0),
    text_content TEXT NOT NULL,
    character_count INTEGER NOT NULL CHECK (character_count >= 0),
    script_hint VARCHAR(16) NOT NULL CHECK (script_hint IN ('arabic','latin','mixed','other','unknown')),
    content_sha256 VARCHAR(64) NOT NULL,
    index_status VARCHAR(16) NOT NULL CHECK (index_status IN ('pending','indexed','failed')),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL,
    UNIQUE(file_id, extractor_version, source_path)
);
CREATE INDEX IF NOT EXISTS resilience_library_text_file_idx
    ON resilience_library_text_documents(file_id, ordinal);
CREATE INDEX IF NOT EXISTS resilience_library_text_index_idx
    ON resilience_library_text_documents(index_status, updated_at);

CREATE TABLE IF NOT EXISTS resilience_library_index_outbox (
    id VARCHAR(36) PRIMARY KEY,
    document_id VARCHAR(36) NOT NULL REFERENCES resilience_library_text_documents(id),
    payload_sha256 VARCHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL CHECK (status IN ('pending','processing','done','failed')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    available_at VARCHAR(40) NOT NULL,
    lease_until VARCHAR(40),
    last_error VARCHAR(1000),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL,
    UNIQUE(document_id, payload_sha256)
);
CREATE INDEX IF NOT EXISTS resilience_library_outbox_claim_idx
    ON resilience_library_index_outbox(status, available_at, created_at);
