-- Distinguish stale endpoint responses from a new owner or re-registration.
-- Nullable for compatibility with the predecessor writer; new code will not
-- use a NULL generation to deactivate an endpoint. Historical SQL unchanged.
ALTER TABLE notification_push_endpoint_owners ADD COLUMN generation CHAR(32) NULL;
UPDATE notification_push_endpoint_owners SET generation=LOWER(REPLACE(UUID(),'-','')) WHERE generation IS NULL;
