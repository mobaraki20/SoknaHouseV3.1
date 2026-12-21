-- Archive marker only: routine upgrade never archives any existing job.
ALTER TABLE print_jobs ADD COLUMN recovery_archived_at DATETIME NULL DEFAULT NULL;
ALTER TABLE print_claim_requests ADD COLUMN recovery_archived_at DATETIME NULL DEFAULT NULL;
