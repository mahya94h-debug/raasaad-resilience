ALTER TABLE resilience_sources ADD COLUMN tenant_id VARCHAR(64);
ALTER TABLE resilience_sources ADD COLUMN site_claim_id VARCHAR(36);

CREATE TABLE IF NOT EXISTS resilience_site_claims (
    id VARCHAR(36) PRIMARY KEY,
    tenant_id VARCHAR(64) NOT NULL,
    host VARCHAR(253) NOT NULL UNIQUE,
    token_hash VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL CHECK (status IN ('pending_verification','verified','expired','rejected')),
    created_at VARCHAR(40) NOT NULL,
    expires_at VARCHAR(40) NOT NULL,
    verified_at VARCHAR(40),
    source_id VARCHAR(36)
);
CREATE INDEX IF NOT EXISTS resilience_site_claims_tenant_idx ON resilience_site_claims(tenant_id, created_at);
CREATE INDEX IF NOT EXISTS resilience_sources_tenant_idx ON resilience_sources(tenant_id);
