-- QA UNIFIED MIGRATION: original QA filename 0080_partial_order_payment_reversals.sql; R306 has 0083; forward-only; unvalidated on MariaDB.
-- QA only: a signed reversal document can credit just one order round from a mixed itemized receipt.
-- Existing completed receipts remain immutable. Full reversal still uses reverses_settlement_id.
ALTER TABLE settlement_records
    ADD COLUMN partial_reversal_source_id BIGINT UNSIGNED NULL AFTER reverses_settlement_id,
    ADD COLUMN partial_reversal_order_id BIGINT UNSIGNED NULL AFTER partial_reversal_source_id,
    ADD CONSTRAINT fk_partial_reversal_source FOREIGN KEY (partial_reversal_source_id) REFERENCES settlement_records(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD CONSTRAINT fk_partial_reversal_order FOREIGN KEY (partial_reversal_order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD UNIQUE KEY uq_partial_reversal_source_order (partial_reversal_source_id,partial_reversal_order_id),
    ADD INDEX idx_partial_reversal_order (partial_reversal_order_id);
