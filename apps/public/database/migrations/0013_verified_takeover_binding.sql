-- Only newly guarded transfers may change the implicit Public installation binding.
ALTER TABLE installation_takeovers ADD COLUMN binding_epoch BIGINT UNSIGNED NULL DEFAULT NULL AFTER completed_at;
