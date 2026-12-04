-- Account classification from the Excel REMARKS column (php/api_account_status.php).
-- Self-healed by ihc_ensure_account_class() in php/legacy-import.php; this file
-- is for fresh databases. ONGOING = Floating Accounts, FINISHED / CANCELLED =
-- their own pages, REVIEW (or NULL) = needs manual review.
USE ihc;

ALTER TABLE contracts
  ADD COLUMN account_class         VARCHAR(12)  NULL,
  ADD COLUMN account_class_remarks VARCHAR(255) NULL,
  ADD COLUMN account_class_source  VARCHAR(20)  NULL,
  ADD COLUMN account_class_at      DATETIME     NULL,
  ADD COLUMN account_class_by      VARCHAR(100) NULL,
  ADD KEY idx_contracts_account_class (officer_id, account_class);
