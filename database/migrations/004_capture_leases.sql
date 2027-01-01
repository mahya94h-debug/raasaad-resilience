ALTER TABLE resilience_captures ADD COLUMN attempt_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE resilience_captures ADD COLUMN lease_token_hash VARCHAR(64);
ALTER TABLE resilience_captures ADD COLUMN lease_expires_at VARCHAR(40);
ALTER TABLE resilience_captures ADD COLUMN last_error_code VARCHAR(64);

CREATE INDEX IF NOT EXISTS resilience_captures_lease_idx
    ON resilience_captures(status, lease_expires_at, created_at);
