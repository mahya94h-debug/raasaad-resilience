CREATE TABLE IF NOT EXISTS resilience_sources (
    id VARCHAR(36) PRIMARY KEY,
    host VARCHAR(253) NOT NULL UNIQUE,
    status VARCHAR(24) NOT NULL CHECK (status IN ('pending_review','active','paused','rejected')),
    rights_basis VARCHAR(40) NOT NULL CHECK (rights_basis IN ('public_access_policy','open_license','explicit_authorization')),
    policy_version VARCHAR(64) NOT NULL,
    robots_required SMALLINT NOT NULL DEFAULT 1,
    max_requests_per_minute INTEGER NOT NULL CHECK (max_requests_per_minute BETWEEN 1 AND 30),
    retention_days INTEGER NOT NULL CHECK (retention_days BETWEEN 1 AND 3650),
    created_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_sources_status_idx ON resilience_sources(status);

CREATE TABLE IF NOT EXISTS resilience_captures (
    id VARCHAR(36) PRIMARY KEY,
    source_id VARCHAR(36) NOT NULL REFERENCES resilience_sources(id),
    path VARCHAR(2048) NOT NULL,
    idempotency_key VARCHAR(128) NOT NULL UNIQUE,
    status VARCHAR(24) NOT NULL CHECK (status IN ('queued','fetching','stored','rejected','failed')),
    created_at VARCHAR(40) NOT NULL,
    completed_at VARCHAR(40),
    sha256 VARCHAR(64)
);
CREATE INDEX IF NOT EXISTS resilience_captures_queue_idx ON resilience_captures(status, created_at);
CREATE INDEX IF NOT EXISTS resilience_captures_source_idx ON resilience_captures(source_id, created_at);
