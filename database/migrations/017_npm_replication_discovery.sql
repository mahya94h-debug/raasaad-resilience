CREATE TABLE IF NOT EXISTS resilience_npm_change_queue (
    package_name VARCHAR(214) PRIMARY KEY,
    last_change_seq VARCHAR(200) NOT NULL,
    is_deleted SMALLINT NOT NULL DEFAULT 0 CHECK (is_deleted IN (0,1)),
    status VARCHAR(24) NOT NULL CHECK (status IN ('pending','metadata_fetched','withdrawn')),
    last_seen_at VARCHAR(40) NOT NULL,
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_npm_change_queue_status_idx
    ON resilience_npm_change_queue(status, updated_at);
