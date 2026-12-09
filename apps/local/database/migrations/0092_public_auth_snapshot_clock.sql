-- Persistent, per-authority auth snapshot clock; no business rows altered.
CREATE TABLE IF NOT EXISTS public_auth_snapshot_clock (
    installation_id VARCHAR(96) NOT NULL,
    authority_epoch BIGINT UNSIGNED NOT NULL,
    sequence_no BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (installation_id,authority_epoch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
