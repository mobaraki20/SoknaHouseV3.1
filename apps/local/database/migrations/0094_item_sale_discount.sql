-- The existing price remains the effective sale price. No historical order is changed.
ALTER TABLE items
    ADD COLUMN discount_reference_price BIGINT UNSIGNED NULL,
    ADD COLUMN discount_type VARCHAR(8) NULL,
    ADD COLUMN discount_value BIGINT UNSIGNED NULL;
