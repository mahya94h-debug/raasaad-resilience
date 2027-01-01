ALTER TABLE resilience_sources ADD COLUMN next_request_at VARCHAR(40);
CREATE INDEX IF NOT EXISTS resilience_sources_rate_slot_idx
    ON resilience_sources(status, next_request_at, max_requests_per_minute);
