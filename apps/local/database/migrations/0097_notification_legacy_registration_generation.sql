-- Append-only compatibility: every endpoint registration gets a new identity,
-- including the exact predecessor's INSERT ... ON DUPLICATE KEY UPDATE.
-- Generation is an opaque uniqueness marker, not a credential.
CREATE TRIGGER sokna_notification_owner_generation_insert
BEFORE INSERT ON notification_push_endpoint_owners
FOR EACH ROW SET NEW.generation = IF(NEW.generation IS NULL OR NEW.generation = '', REPLACE(UUID(), '-', ''), NEW.generation);
CREATE TRIGGER sokna_notification_owner_generation_update
BEFORE UPDATE ON notification_push_endpoint_owners
FOR EACH ROW SET NEW.generation = IF(NEW.generation IS NULL OR NEW.generation = '' OR NEW.generation <=> OLD.generation, REPLACE(UUID(), '-', ''), NEW.generation);
