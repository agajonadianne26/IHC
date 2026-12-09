-- Speeds up clerk dashboard lookups by contract and collection totals by officer.
USE ihc;

ALTER TABLE payments
  ADD KEY idx_payments_contract_id (contract_id),
  ADD KEY idx_payments_posted_by (posted_by);
