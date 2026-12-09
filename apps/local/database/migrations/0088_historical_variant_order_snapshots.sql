-- N21-033: preserve order-time variant/family classification without rewriting history.
-- Old rows can be mapped to the CURRENT family, but that is not historical proof.
-- No sale amounts, inventory or previously recorded classification are changed.
ALTER TABLE order_items
    ADD COLUMN variant_family_id_snapshot INT UNSIGNED NULL AFTER category_snapshot_quality,
    ADD COLUMN variant_family_key_snapshot VARCHAR(80) NULL AFTER variant_family_id_snapshot,
    ADD COLUMN variant_family_name_snapshot VARCHAR(160) NULL AFTER variant_family_key_snapshot,
    ADD COLUMN variant_label_snapshot VARCHAR(80) NULL AFTER variant_family_name_snapshot,
    ADD COLUMN variant_snapshot_quality VARCHAR(24) NOT NULL DEFAULT 'unknown' AFTER variant_label_snapshot;

UPDATE order_items oi
LEFT JOIN item_variant_members vm ON vm.item_id=oi.item_id
LEFT JOIN item_variant_families f ON f.id=vm.family_id
SET oi.variant_family_id_snapshot=f.id,
    oi.variant_family_key_snapshot=f.family_key,
    oi.variant_family_name_snapshot=f.name,
    oi.variant_label_snapshot=vm.label,
    oi.variant_snapshot_quality=CASE WHEN f.id IS NOT NULL THEN 'migrated_current' ELSE 'unknown' END
WHERE oi.variant_snapshot_quality='unknown';

ALTER TABLE order_items
    ADD CONSTRAINT ck_order_item_variant_snapshot_quality
    CHECK (variant_snapshot_quality IN ('exact_order','not_applicable','migrated_current','unknown')),
    ADD INDEX idx_order_items_variant_history (variant_family_id_snapshot,order_id);
