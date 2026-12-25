-- LOCAL-R15: manager-only closeout for old preparation follow-ups, explicit customer archive, and campaign banner destinations.
ALTER TABLE subscribers
    ADD COLUMN archived_at DATETIME NULL DEFAULT NULL AFTER active,
    ADD INDEX idx_subscribers_archived_at (archived_at,active);

ALTER TABLE marketing_campaigns
    ADD COLUMN target_url VARCHAR(500) NULL AFTER body;

CREATE TABLE IF NOT EXISTS order_preparation_adjustment_followups (
    adjustment_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(300) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (adjustment_id),
    INDEX idx_order_preparation_followup_order (order_id,created_at),
    CONSTRAINT fk_order_preparation_followup_adjustment
        FOREIGN KEY (adjustment_id) REFERENCES order_item_adjustments(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_preparation_followup_order
        FOREIGN KEY (order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_preparation_followup_actor
        FOREIGN KEY (actor_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
