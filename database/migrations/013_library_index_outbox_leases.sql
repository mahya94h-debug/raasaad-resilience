ALTER TABLE resilience_library_index_outbox ADD COLUMN lease_token VARCHAR(96);
ALTER TABLE resilience_library_index_outbox ADD COLUMN lease_owner VARCHAR(100);
