CREATE TABLE IF NOT EXISTS resilience_source_review_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id VARCHAR(36) NOT NULL REFERENCES resilience_sources(id),
    from_status VARCHAR(24) NOT NULL,
    to_status VARCHAR(24) NOT NULL,
    action VARCHAR(16) NOT NULL CHECK (action IN ('approve','reject','pause','resume')),
    reason VARCHAR(500) NOT NULL,
    operator_id VARCHAR(64) NOT NULL,
    created_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_source_review_events_source_idx
    ON resilience_source_review_events(source_id, id);
