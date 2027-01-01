CREATE TABLE IF NOT EXISTS resilience_library_index_purge_outbox (
    id VARCHAR(36) PRIMARY KEY,
    item_id VARCHAR(36) NOT NULL REFERENCES resilience_library_items(id),
    document_id VARCHAR(36) NOT NULL REFERENCES resilience_library_text_documents(id),
    status VARCHAR(16) NOT NULL CHECK (status IN ('pending','processing','done','failed','cancelled')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    available_at VARCHAR(40) NOT NULL,
    lease_until VARCHAR(40),
    lease_token VARCHAR(96),
    lease_owner VARCHAR(100),
    last_error VARCHAR(1000),
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_library_purge_claim_idx
    ON resilience_library_index_purge_outbox(status, available_at, created_at);
CREATE INDEX IF NOT EXISTS resilience_library_purge_item_idx
    ON resilience_library_index_purge_outbox(item_id, status);
