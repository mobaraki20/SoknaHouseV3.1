-- QA UNIFIED MIGRATION: original QA filename 0079_order_cancellation_batches.sql; R306 has 0083; forward-only; unvalidated on MariaDB.
-- QA work only. One idempotent transaction for one round or all active rounds.
CREATE TABLE IF NOT EXISTS order_cancellation_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id VARCHAR(96) NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    scope VARCHAR(12) NOT NULL,
    target_order_id BIGINT UNSIGNED NULL,
    cancelled_order_ids_json JSON NOT NULL,
    reason VARCHAR(250) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_order_cancel_batch_request (request_id),
    INDEX idx_order_cancel_batch_session (session_id,created_at),
    CONSTRAINT fk_order_cancel_batch_session FOREIGN KEY (session_id) REFERENCES table_sessions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_order_cancel_batch_target FOREIGN KEY (target_order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_order_cancel_batch_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT ck_order_cancel_batch_scope CHECK (scope IN ('round','all')),
    CONSTRAINT ck_order_cancel_batch_reason CHECK (CHAR_LENGTH(TRIM(reason))>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
