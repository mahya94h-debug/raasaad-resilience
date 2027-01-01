ALTER TABLE resilience_sources ADD COLUMN robots_next_refresh_at VARCHAR(40);
CREATE INDEX IF NOT EXISTS resilience_sources_robots_refresh_idx
    ON resilience_sources(status, robots_required, robots_next_refresh_at);
