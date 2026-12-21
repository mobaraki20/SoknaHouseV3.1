-- C06: multiple completed allocations, exactly one unresolved external transfer per session.
-- Existing historical rows remain legacy_full; no amount, snapshot or receipt is rewritten.
ALTER TABLE accommodation_transfers
 ADD COLUMN allocation_mode VARCHAR(20) NOT NULL DEFAULT 'legacy_full',
 ADD COLUMN prepare_request_id VARCHAR(96) NULL,
 ADD COLUMN prepare_fingerprint CHAR(64) NULL,
 ADD COLUMN expected_remaining_total BIGINT UNSIGNED NULL,
 ADD COLUMN selection_json JSON NULL,
 ADD COLUMN wire_invoice_snapshot_json JSON NULL,
 ADD COLUMN active_session_guard BIGINT UNSIGNED NULL,
 ADD UNIQUE KEY uq_accommodation_active_session (active_session_guard),
 ADD UNIQUE KEY uq_accommodation_prepare_request (prepare_request_id),
 ADD KEY idx_accommodation_session (session_id,id),
 ADD CONSTRAINT ck_accommodation_allocation_mode CHECK (allocation_mode IN ('legacy_full','itemized')),
 ADD CONSTRAINT fk_accommodation_active_session FOREIGN KEY (active_session_guard) REFERENCES table_sessions(id) ON UPDATE CASCADE ON DELETE RESTRICT;

-- Keep historical UNIQUE(session_id) until the new invariant is populated and enforced.
CREATE TRIGGER IF NOT EXISTS trg_accommodation_active_guard_bi BEFORE INSERT ON accommodation_transfers FOR EACH ROW SET NEW.active_session_guard=IF(NEW.resolved_at IS NULL,NEW.session_id,NULL);
CREATE TRIGGER IF NOT EXISTS trg_accommodation_active_guard_bu BEFORE UPDATE ON accommodation_transfers FOR EACH ROW SET NEW.active_session_guard=IF(NEW.resolved_at IS NULL,NEW.session_id,NULL);
UPDATE accommodation_transfers SET active_session_guard=IF(resolved_at IS NULL,session_id,NULL),updated_at=updated_at;
ALTER TABLE accommodation_transfers DROP KEY uq_m511_accommodation_session;
