-- Import Table history (admin Import Table module + clerk Import Accounts).
-- One row per successful commit: who imported, for which clerk, the file and
-- cutoff, and the imported / updated / skipped / rejected counts.
-- Self-healed by ihc_ensure_import_history() in php/legacy-import.php; this
-- file is for fresh databases.
USE ihc;

CREATE TABLE IF NOT EXISTS import_history (
    id INT NOT NULL AUTO_INCREMENT,
    batch_id INT NULL,
    actor_id VARCHAR(100) NOT NULL,
    actor_name VARCHAR(150) NOT NULL,
    actor_role VARCHAR(20) NOT NULL DEFAULT 'clerk',
    officer_id VARCHAR(100) NOT NULL,
    officer_name VARCHAR(150) NULL,
    file_name VARCHAR(255) NULL,
    cutoff_label VARCHAR(40) NULL,
    rows_total INT NOT NULL DEFAULT 0,
    imported INT NOT NULL DEFAULT 0,
    updated INT NOT NULL DEFAULT 0,
    skipped INT NOT NULL DEFAULT 0,
    rejected INT NOT NULL DEFAULT 0,
    payments_count INT NOT NULL DEFAULT 0,
    total_balance DECIMAL(15,2) NOT NULL DEFAULT 0,
    total_collected DECIMAL(15,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'COMMITTED',
    message TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ih_batch (batch_id),
    KEY idx_ih_actor (actor_id),
    KEY idx_ih_officer (officer_id),
    KEY idx_ih_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
