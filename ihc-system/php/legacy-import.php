<?php
declare(strict_types=1);

/**
 * Schema self-heal for the collection-Excel import (php/api_import.php) and
 * the admin Staff modal's officer code (php/api_admin.php). Mirrors
 * backend/migrations/014_legacy_account_import_ihc.sql. DDL commits
 * implicitly in MySQL, so call these OUTSIDE any transaction.
 */

function ihc_ensure_officer_code(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM officers') as $c) $cols[$c['Field']] = true;
    if (!isset($cols['officer_code'])) {
        $pdo->exec('ALTER TABLE officers ADD COLUMN officer_code VARCHAR(20) NULL');
        $pdo->exec('ALTER TABLE officers ADD UNIQUE KEY uq_officers_code (officer_code)');
    }
    $done = true;
}

function ihc_ensure_legacy_contract_columns(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM contracts') as $c) $cols[$c['Field']] = true;
    $add = [
        'is_legacy'             => 'TINYINT(1) NOT NULL DEFAULT 0',
        'needs_completion'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        'legacy_code'           => 'VARCHAR(30) NULL',
        'buyer_code'            => 'VARCHAR(30) NULL',
        'company'               => 'VARCHAR(20) NULL',
        'branch'                => 'VARCHAR(60) NULL',
        'financing_type'        => 'VARCHAR(60) NULL',
        'receivable_status'     => 'VARCHAR(60) NULL',
        'collection_type'       => 'VARCHAR(60) NULL',
        'sales_officer'         => 'VARCHAR(100) NULL',
        'rs_date'               => 'DATE NULL',
        'pdc'                   => 'VARCHAR(20) NULL',
        'account_status'        => 'VARCHAR(100) NULL',
        'account_remarks'       => 'VARCHAR(255) NULL',
        'monthly_amortization'  => 'DECIMAL(15,2) NULL',
        'opening_balance'       => 'DECIMAL(15,2) NULL',
        'opening_balance_as_of' => 'DATE NULL',
        'legacy_data'           => 'LONGTEXT NULL',
        'imported_at'           => 'DATETIME NULL',
        'imported_by'           => 'VARCHAR(100) NULL',
        'import_batch_id'       => 'INT NULL',
        // Imported without a usable monthly amount (or balance): no schedule,
        // no dues, no reminders until the clerk sets the monthly.
        'needs_monthly'         => 'TINYINT(1) NOT NULL DEFAULT 0',
        // The Excel's month-by-month projection {"2026-11": 10420.22, ...};
        // the "Expected (Excel)" figure in Dues & Performance sums these.
        'legacy_projection'     => 'LONGTEXT NULL',
    ];
    foreach ($add as $name => $def) {
        if (!isset($cols[$name])) $pdo->exec('ALTER TABLE contracts ADD COLUMN `' . $name . '` ' . $def);
    }
    if (!isset($cols['legacy_code'])) {
        $pdo->exec('ALTER TABLE contracts ADD KEY idx_contracts_legacy_code (legacy_code)');
    }
    if (!isset($cols['legacy_projection'])) ihc_backfill_projection($pdo);
    $done = true;
}

/**
 * Month columns of the collection Excel → {"YYYY-MM": amount}. The sheet has
 * JAN..DEC of the cutoff year, then JAN..DEC of the next year (saved in
 * legacy_data as "JAN (2)".."DEC (2)"). Text cells ("N/A", "advance") and
 * zeros are left out, exactly like the Excel's own SUM.
 */
function ihc_projection_from_raw(array $raw, int $year): array {
    $months = ['JAN','FEB','MAR','APR','MAY','JUN','JUL','AUG','SEP','OCT','NOV','DEC'];
    $out = [];
    foreach ([0 => '', 1 => ' (2)'] as $yOff => $suffix) {
        foreach ($months as $i => $m) {
            $v = $raw[$m . $suffix] ?? null;
            if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', trim($v)))) {
                $n = (float)$v;
                if (abs($n) > 0.0001) $out[sprintf('%04d-%02d', $year + $yOff, $i + 1)] = $n;
            }
        }
    }
    // Monthly workbooks label the cutoff projection "<MONTH> PROJECTION"
    // (e.g. "NOV PROJECTION"), not a bare month name. Compile those too.
    foreach ($raw as $key => $value) {
        $k = strtoupper(trim(preg_replace('/\s+/', ' ', (string)$key)));
        if (!preg_match('/^([A-Z]+)(?:\s*\(2\))?\s+PROJECTION$/', $k, $m)) continue;
        $idx = array_search(substr($m[1], 0, 3), $months, true);
        if ($idx === false) continue;
        if (!(is_int($value) || is_float($value) || (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', trim($value))))) continue;
        $n = (float)$value;
        if (abs($n) > 0.0001) {
            $out[sprintf('%04d-%02d', $year + (strpos($k, '(2)') !== false ? 1 : 0), $idx + 1)] = $n;
        }
    }
    return $out;
}

/** One-time fill of legacy_projection for accounts imported before the column existed. */
function ihc_backfill_projection(PDO $pdo): void {
    $rows = $pdo->query('SELECT id, legacy_data, opening_balance_as_of FROM contracts
                         WHERE legacy_data IS NOT NULL AND legacy_projection IS NULL')->fetchAll();
    $upd = $pdo->prepare('UPDATE contracts SET legacy_projection = ? WHERE id = ?');
    foreach ($rows as $r) {
        $raw = json_decode((string)$r['legacy_data'], true);
        if (!is_array($raw)) continue;
        $year = $r['opening_balance_as_of'] ? (int)substr((string)$r['opening_balance_as_of'], 0, 4) : (int)date('Y');
        $upd->execute([json_encode(ihc_projection_from_raw($raw, $year)), (int)$r['id']]);
    }
}

/**
 * One row per Import commit. A batch stays FOR_VERIFICATION until the clerk
 * confirms it: until then its accounts can be edited or the whole batch undone
 * (php/api_import.php), and automated reminders skip them. The id lists let an
 * undo remove exactly what the import created and restore units it relinked.
 */
function ihc_ensure_import_batches(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS import_batches (
            id INT NOT NULL AUTO_INCREMENT,
            officer_id VARCHAR(100) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'FOR_VERIFICATION',
            file_name VARCHAR(255) NULL,
            cutoff_label VARCHAR(40) NULL,
            as_of DATE NULL,
            contracts_count INT NOT NULL DEFAULT 0,
            payments_count INT NOT NULL DEFAULT 0,
            total_balance DECIMAL(15,2) NOT NULL DEFAULT 0,
            total_collected DECIMAL(15,2) NOT NULL DEFAULT 0,
            unit_ids_created TEXT NULL,
            unit_links TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at DATETIME NULL,
            undone_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY idx_import_batches_officer (officer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
    // Added later: how many rows of this clerk the file had, and the ones not
    // imported (with the reason) so nothing is silently left behind.
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM import_batches') as $c) $cols[$c['Field']] = true;
    if (!isset($cols['file_rows'])) $pdo->exec('ALTER TABLE import_batches ADD COLUMN file_rows INT NULL');
    if (!isset($cols['skipped_rows'])) $pdo->exec('ALTER TABLE import_batches ADD COLUMN skipped_rows LONGTEXT NULL');
    if (!isset($cols['already_rows'])) $pdo->exec('ALTER TABLE import_batches ADD COLUMN already_rows INT NULL');
    // Existing accounts this batch updated (a re-upload). Counted apart from the
    // accounts it created so the two are never mixed in a batch's totals.
    if (!isset($cols['updated_count'])) $pdo->exec('ALTER TABLE import_batches ADD COLUMN updated_count INT NOT NULL DEFAULT 0');
    // One row per existing account a batch updated: what it looked like before,
    // so undoing THAT batch restores it and never touches another batch's work.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS import_batch_updates (
            id INT NOT NULL AUTO_INCREMENT,
            batch_id INT NOT NULL,
            contract_id INT NOT NULL,
            before_json LONGTEXT NOT NULL,
            removed_payments_json LONGTEXT NULL,
            removed_allocations_json LONGTEXT NULL,
            added_payment_id INT NULL,
            marker_payment_ids TEXT NULL,
            snapshot_id INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_ibu_batch (batch_id),
            KEY idx_ibu_contract (contract_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
    $done = true;
}

/**
 * Audit trail of Import Table runs (admin or clerk). One row per successful
 * commit: who imported, for which clerk, the file/cutoff, and how many rows
 * were imported, updated, skipped and rejected. Mirrors migration 019.
 */
function ihc_ensure_import_history(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS import_history (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
    $done = true;
}

/**
 * Month history from an older collection workbook (e.g. the October sheet when
 * the accounts were imported as of November). Reporting only: it never
 * touches balances or the installment schedule. One row per Excel row and
 * month — including accounts no longer in the system (fully paid/cancelled,
 * contract_id NULL) so the month's totals equal the workbook.
 */
function ihc_ensure_month_snapshots(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS legacy_month_snapshots (
            id INT NOT NULL AUTO_INCREMENT,
            officer_id VARCHAR(100) NOT NULL,
            month CHAR(7) NOT NULL,
            contract_id INT NULL,
            legacy_code VARCHAR(50) NULL,
            client_name VARCHAR(255) NOT NULL,
            property VARCHAR(500) NULL,
            account_status VARCHAR(100) NULL,
            ar_balance DECIMAL(20,6) NOT NULL DEFAULT 0,
            actual_due DECIMAL(20,6) NOT NULL DEFAULT 0,
            arrears DECIMAL(20,6) NOT NULL DEFAULT 0,
            total_due DECIMAL(20,6) NULL,
            collected DECIMAL(20,6) NOT NULL DEFAULT 0,
            due_date DATE NULL,
            pay_date DATE NULL,
            source_file VARCHAR(255) NULL,
            row_no INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_lms_month (month, officer_id),
            KEY idx_lms_contract (contract_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
    $done = true;
}

/** Contract ids whose import batch is still awaiting the clerk's
 *  confirmation — automated reminders must skip them. Never throws. */
function ihc_unverified_import_contract_ids(PDO $pdo): array {
    try {
        $ids = [];
        $sql = "SELECT c.id FROM contracts c
                JOIN import_batches b ON b.id = c.import_batch_id
                WHERE b.status = 'FOR_VERIFICATION'";
        foreach ($pdo->query($sql) as $r) $ids[(int)$r['id']] = true;
        return $ids;
    } catch (Throwable $e) {
        return []; // tables/columns not created yet → nothing is pending
    }
}

/**
 * Account classification from the Excel REMARKS column (php/api_account_status.php,
 * migration 017). contracts.account_class:
 *   ONGOING   → Floating Accounts
 *   FINISHED  → Fully Paid Accounts (REMARKS word: FULLY PAID; FINISHED still accepted)
 *   CANCELLED → Cancelled Accounts
 *   REVIEW    → remarks blank / not one of the three words (manual review)
 *   NULL      → never classified yet (also shown under manual review)
 * Only the clerk's upload (or a manual review decision) sets it — never
 * payment completion. Balances and payment history are not touched.
 */
function ihc_ensure_account_class(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM contracts') as $c) $cols[$c['Field']] = true;
    $add = [
        'account_class'         => 'VARCHAR(12) NULL',
        'account_class_remarks' => 'VARCHAR(255) NULL',
        'account_class_source'  => 'VARCHAR(20) NULL',
        'account_class_at'      => 'DATETIME NULL',
        'account_class_by'      => 'VARCHAR(100) NULL',
    ];
    foreach ($add as $name => $def) {
        if (!isset($cols[$name])) $pdo->exec('ALTER TABLE contracts ADD COLUMN `' . $name . '` ' . $def);
    }
    if (!isset($cols['account_class'])) {
        try { $pdo->exec('ALTER TABLE contracts ADD KEY idx_contracts_account_class (officer_id, account_class)'); } catch (Throwable $e) { /* index is optional */ }
    }
    $done = true;
}

/** REMARKS cell → ONGOING | FINISHED | CANCELLED, or null when blank/unrecognized. Exact word only. */
function ihc_class_from_remarks(string $remarks): ?string {
    $u = strtoupper(trim(preg_replace('/\s+/', ' ', $remarks)));
    $u = rtrim($u, " .!");
    // "FULLY PAID" is the current word for a finished account (internal value stays FINISHED).
    // FINISHED is still accepted so older workbooks keep working.
    if (in_array($u, ['FULLY PAID', 'FULLYPAID', 'FULLY-PAID'], true)) $u = 'FINISHED';
    return in_array($u, ['ONGOING', 'FINISHED', 'CANCELLED'], true) ? $u : null;
}

/**
 * Is this contract an ACTIVE account?
 * Active = still being collected: not Fully Paid / Cancelled (account_class,
 * set from the REMARKS column) and its Excel Status is not Cancelled,
 * For Cancellation or Bad Debts. Everything else (CURRENT, PAST DUE, ADVANCE,
 * NEW RS, Floating, accounts not yet classified, ...) counts as active.
 */
function ihc_is_active_account(array $c): bool {
    $class = strtoupper(trim((string)($c['account_class'] ?? '')));
    if ($class === 'FINISHED' || $class === 'CANCELLED') return false;
    $st = strtoupper(trim(preg_replace('/\s+/', ' ', (string)($c['account_status'] ?? ''))));
    return !in_array($st, ['CANCELLED', 'FOR CANCELLATION', 'BAD DEBTS'], true);
}
