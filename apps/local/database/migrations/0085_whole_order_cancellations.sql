-- QA UNIFIED MIGRATION: original QA filename 0078_whole_order_cancellations.sql; R306 has 0083; forward-only; unvalidated on MariaDB.
-- QA: whole unpaid order cancellation with one reason/confirmation, regardless of preparation print.
-- Paid items require a separate credit/refund flow; existing settlement snapshots are immutable.
CREATE TABLE IF NOT EXISTS whole_order_cancellations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    request_id VARCHAR(96) NOT NULL,
    reason VARCHAR(250) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    original_total BIGINT UNSIGNED NOT NULL,
    preparation_dispatched TINYINT(1) NOT NULL DEFAULT 0,
    inventory_reversal_requested TINYINT(1) NOT NULL DEFAULT 0,
    preparation_notice_job_id BIGINT UNSIGNED NULL,
    preparation_notice_status VARCHAR(24) NOT NULL DEFAULT 'not_required',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_whole_cancel_order (order_id),
    UNIQUE KEY uq_whole_cancel_request (request_id),
    CONSTRAINT fk_whole_cancel_order FOREIGN KEY (order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_whole_cancel_user FOREIGN KEY (actor_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_whole_cancel_print FOREIGN KEY (preparation_notice_job_id) REFERENCES print_jobs(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT ck_whole_cancel_reason CHECK (CHAR_LENGTH(TRIM(reason))>0),
    CONSTRAINT ck_whole_cancel_print_status CHECK (preparation_notice_status IN ('not_required','pending','blocked','failed','unavailable','submitted','reserved','claimed','started','unknown','recovery_hold','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
