-- Keep ordered auth fencing across process restarts and authority re-enrollment.
CREATE TABLE IF NOT EXISTS auth_snapshot_watermarks (
    installation_id VARCHAR(96) NOT NULL PRIMARY KEY,
    authority_epoch BIGINT UNSIGNED NOT NULL,
    sequence_no BIGINT UNSIGNED NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    CONSTRAINT fk_auth_snapshot_installation FOREIGN KEY(installation_id) REFERENCES installations(installation_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
