ALTER TABLE resilience_sources ADD COLUMN robots_crawl_delay_seconds REAL NOT NULL DEFAULT 0 CHECK (robots_crawl_delay_seconds BETWEEN 0 AND 300);
CREATE INDEX IF NOT EXISTS resilience_sources_robots_rate_idx
    ON resilience_sources(status, robots_crawl_delay_seconds, next_request_at);
