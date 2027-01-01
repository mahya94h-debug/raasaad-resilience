ALTER TABLE resilience_sources
    ADD COLUMN robots_policy_status VARCHAR(16) NOT NULL DEFAULT 'pending'
    CHECK (robots_policy_status IN ('pending','available','unavailable'));
ALTER TABLE resilience_sources ADD COLUMN robots_policy_sha256 VARCHAR(64);
ALTER TABLE resilience_sources ADD COLUMN robots_checked_at VARCHAR(40);
CREATE INDEX IF NOT EXISTS resilience_sources_robots_status_idx
    ON resilience_sources(status, robots_required, robots_policy_status);
ALTER TABLE resilience_sources ADD COLUMN robots_policy_content TEXT;
