-- Immutable corrections to the financial facts of an actually prepared staff consumption.
-- Physical consumption and original policy/line snapshots remain unchanged.
CREATE TABLE IF NOT EXISTS staff_consumption_corrections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    consumption_id BIGINT UNSIGNED NOT NULL,
    previous_correction_id BIGINT UNSIGNED NULL,
    ledger_entry_id BIGINT UNSIGNED NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    request_id VARCHAR(80) NOT NULL,
    disposition VARCHAR(20) NOT NULL,
    previous_payable_amount BIGINT UNSIGNED NOT NULL,
    corrected_payable_amount BIGINT UNSIGNED NOT NULL,
    amount_delta BIGINT NOT NULL,
    reason VARCHAR(200) NOT NULL,
    occurred_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_sc100_document FOREIGN KEY (consumption_id) REFERENCES staff_consumptions(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sc100_previous FOREIGN KEY (previous_correction_id) REFERENCES staff_consumption_corrections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sc100_ledger FOREIGN KEY (ledger_entry_id) REFERENCES staff_account_ledger(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sc100_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT ck_sc100_disposition CHECK (disposition IN ('consumed','wasted')),
    CONSTRAINT ck_sc100_delta CHECK (CAST(corrected_payable_amount AS SIGNED)-CAST(previous_payable_amount AS SIGNED)=amount_delta),
    CONSTRAINT ck_sc100_ledger CHECK ((amount_delta=0 AND ledger_entry_id IS NULL) OR (amount_delta<>0 AND ledger_entry_id IS NOT NULL)),
    UNIQUE KEY uq_sc100_request (request_id),
    UNIQUE KEY uq_sc100_ledger (ledger_entry_id),
    INDEX idx_sc100_document (consumption_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
