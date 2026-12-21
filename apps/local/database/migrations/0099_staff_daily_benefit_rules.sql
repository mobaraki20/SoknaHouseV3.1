ALTER TABLE staff_benefit_policy_rules
    ADD COLUMN daily_quantity_limit SMALLINT UNSIGNED NULL,
    ADD COLUMN requires_rule_id BIGINT UNSIGNED NULL;
