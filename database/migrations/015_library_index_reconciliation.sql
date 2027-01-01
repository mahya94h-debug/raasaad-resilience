CREATE TABLE IF NOT EXISTS resilience_library_index_reconcile_state (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    last_document_id VARCHAR(36),
    lease_token VARCHAR(96),
    lease_owner VARCHAR(100),
    lease_until VARCHAR(40),
    updated_at VARCHAR(40) NOT NULL
);
INSERT OR IGNORE INTO resilience_library_index_reconcile_state
    (id,last_document_id,lease_token,lease_owner,lease_until,updated_at)
VALUES (1,NULL,NULL,NULL,NULL,'1970-01-01T00:00:00+00:00');
