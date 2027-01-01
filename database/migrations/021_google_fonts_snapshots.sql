CREATE TABLE IF NOT EXISTS resilience_google_fonts_snapshots (
    css_sha256 VARCHAR(64) PRIMARY KEY CHECK (length(css_sha256)=64),
    family_name VARCHAR(160) NOT NULL,
    weights_json TEXT NOT NULL,
    italic SMALLINT NOT NULL CHECK (italic IN (0,1)),
    display_value VARCHAR(16) NOT NULL CHECK (display_value IN ('auto','block','swap','fallback','optional')),
    css_bytes INTEGER NOT NULL CHECK (css_bytes > 0 AND css_bytes <= 2097152),
    metadata_json TEXT NOT NULL,
    fetched_at VARCHAR(40) NOT NULL,
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
);
CREATE INDEX IF NOT EXISTS resilience_google_fonts_family_idx
    ON resilience_google_fonts_snapshots(family_name, fetched_at);
