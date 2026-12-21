<?php
declare(strict_types=1);
require_once __DIR__ . '/db-config.php';

// All date()/CURDATE-fallback math must agree with the Node cron (Asia/Manila).
date_default_timezone_set('Asia/Manila');

// Shared installment-schedule math — the clerk and client endpoints include
// this same file, so all three dashboards interpret `payments` identically.
require_once __DIR__ . '/installment-schedule.php';
require_once __DIR__ . '/soa-builder.php';

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
$authUser = ihc_require_auth(['admin', 'clerk']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') ihc_require_csrf();

// This endpoint is read-only apart from explicit admin write actions:
// `reassign` moves a contract between clerks, `assign_unassigned` gives accounts
// that have no clerk yet to one clerk (admin only), and the `staff_*` actions
// manage clerk accounts. Payments are only ever written by post-payment.php.
// Admin-only authorization for the staff actions runs below against officers.
if ($_SERVER['REQUEST_METHOD'] !== 'GET'
    && !($_SERVER['REQUEST_METHOD'] === 'POST'
        && in_array((string)($_GET['action'] ?? ''), ['reassign', 'assign_unassigned', 'staff_create', 'staff_update', 'staff_delete'], true))) {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

try {
    $pdo = ihc_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']);
    exit;
}

// Holding/reservation rows can pre-date their contract; the summary below LEFT
// JOINs prospect_clients, so make sure the table is there (self-heal, cheap).
require_once __DIR__ . '/prospect-clients.php';
try { prospect_ensure_tables($pdo); } catch (Throwable $e) { /* keep serving */ }

soa_ensure_schema($pdo);

// officers.officer_code — the clerk's code in the collection Excel (php/api_import.php).
require_once __DIR__ . '/legacy-import.php';
try { ihc_ensure_officer_code($pdo); } catch (Throwable $e) { /* keep serving */ }
try { ihc_ensure_account_class($pdo); } catch (Throwable $e) { /* keep serving */ }

try {
    $action = isset($_GET['action']) ? (string)$_GET['action'] : 'overview';
    $rawInput = file_get_contents('php://input') ?: '';
    $jsonInput = json_decode($rawInput, true);
    if (!is_array($jsonInput)) $jsonInput = [];
    $jsonInput['actorId'] = (string)$authUser['officerId'];
    $jsonInput['actorName'] = (string)$authUser['name'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_GET['action'])) {
        $action = isset($jsonInput['action']) ? (string)$jsonInput['action'] : '';
    }
    if ($authUser['role'] === 'clerk') {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !in_array($action, ['dues', 'portfolio_report'], true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This clerk report action is not permitted.']);
            exit;
        }
        $_GET['officerId'] = (string)$authUser['officerId'];
    }
    $today = date('Y-m-d');

    // payments.contract_id stores prefixed strings ('CON-19', sometimes bare
    // '7' or 'IHC-14') — fold them onto integer contract ids in PHP instead of
    // SQL JOINs (mixed collations between notifications/payments and contracts
    // blow up at runtime; see AGENTS.md).
    $principalByPayment = [];
    try {
        foreach ($pdo->query('SELECT payment_id, SUM(principal_amount) AS principal_amount FROM payment_allocations GROUP BY payment_id') as $allocation) {
            $principalByPayment[(int)$allocation['payment_id']] = (float)$allocation['principal_amount'];
        }
    } catch (Throwable $e) {
        $principalByPayment = [];
    }
    $paidByContract = [];   // contractId => float
    $paidMonthByContract = []; // contractId => ['YYYY-MM' => float]
    $paysByContract = [];   // contractId => [ ['date','amount'] ] chronological
    foreach ($pdo->query('SELECT id, contract_id, amount, date_collected FROM payments ORDER BY date_collected, id') as $p) {
        if (!preg_match('/(\d+)\s*$/', (string)$p['contract_id'], $m)) continue;
        $key = (int)$m[1];
        $amt = (float)$p['amount'];
        $principalAmt = $principalByPayment[(int)$p['id']] ?? $amt;
        $paidByContract[$key] = ($paidByContract[$key] ?? 0.0) + $amt;
        $month = substr((string)$p['date_collected'], 0, 7);
        $paidMonthByContract[$key][$month] = ($paidMonthByContract[$key][$month] ?? 0.0) + $amt;
        $paysByContract[$key][] = [
            'date' => (string)$p['date_collected'],
            'amount' => $principalAmt,
            'principalAmount' => $principalAmt,
            'cash' => $amt, // actual money received (Dues "Collected")
        ];
    }

    // contracts + assigned clerk (o.id = c.officer_id implicit cast matches the
    // pattern already used by php/api_client.php)
    $contractRows = $pdo->query(
        'SELECT c.*, o.full_name AS clerk_name FROM contracts c LEFT JOIN officers o ON o.id = c.officer_id ORDER BY c.id'
    )->fetchAll();
    $existing = [];
    foreach ($contractRows as $c) $existing[(int)$c['id']] = true;
    $activeIds = [];
    foreach ($contractRows as $c) if (ihc_is_active_account($c)) $activeIds[(int)$c['id']] = true;
    // Drop orphan payments left behind by deleted contracts (e.g. CON-7).
    $livePaid = [];
    foreach ($paidByContract as $k => $v) if (isset($existing[$k])) $livePaid[$k] = $v;

    // notifications: latest row per contract + full history for the log view
    $notifRows = $pdo->query(
        'SELECT id, contract_id, client_email, channel, subject, status, sent_at FROM notifications_logs ORDER BY sent_at ASC, id ASC'
    )->fetchAll();
    $latestNotif = [];
    foreach ($notifRows as $n) {
        if (preg_match('/(\d+)\s*$/', (string)$n['contract_id'], $m)) $latestNotif[(int)$m[1]] = $n;
    }
    $notifStatusOf = function (?array $n): string {
        if (!$n) return 'pending';
        if ($n['status'] === 'sent') return 'sent';
        if ($n['status'] === 'failed') return 'failed';
        return 'pending';
    };

    // Status/type/due-date now all come from ihc_schedule() (see the overview
    // loop below) — the old start_date heuristic is gone so the admin ledger
    // and the clerk ledger describe the same next payment.

    // ---- Audit log ----------------------------------------------------
    if ($action === 'audit_logs') {
        $limit = min(200, max(1, (int)($_GET['limit'] ?? 100)));
        try {
            $st = $pdo->prepare(
                'SELECT id, action, contract_id, from_status, to_status, actor_id, actor_name, details, created_at
                 FROM audit_logs ORDER BY created_at DESC, id DESC LIMIT ' . (int)$limit
            );
            $st->execute();
            $logs = $st->fetchAll();
        } catch (Throwable $e) {
            $logs = [];
        }
        echo json_encode(['success' => true, 'logs' => $logs]);
        exit;
    }

    // ---- Team: every clerk and the clients they enrolled -------------
    if ($action === 'team') {
        $officerRows = $pdo->query(
            "SELECT id, full_name, role, email, officer_code FROM officers ORDER BY (role='admin') ASC, full_name ASC"
        )->fetchAll();

        // Group the contract rows (already fetched above with clerk_name) by
        // their owning clerk. officer_id is VARCHAR and can be non-numeric
        // (e.g. 'DEMO-001'), so group on the raw string rather than casting.
        $byClerk = [];
        foreach ($contractRows as $c) {
            $byClerk[trim((string)($c['officer_id'] ?? ''))][] = $c;
        }

        $describe = function (array $c) use ($paysByContract, $today): array {
            $cid = (int)$c['id'];
            $schedule = ihc_schedule($c, $paysByContract[$cid] ?? []);
            $next = $schedule['next'];
            $total = (float)($c['total_contract_price'] ?? 0);
            $paid = (float)$schedule['paid'];
            $balance = max(0.0, $total - $paid);
            $status = 'current';
            if (!$next) $status = empty($schedule['onHold']) ? 'paid' : 'current'; // floating account: no schedule yet
            elseif ((string)$next['dueDate'] < $today) $status = 'overdue';
            elseif ((string)$next['dueDate'] <= date('Y-m-d', strtotime('+3 days'))) $status = 'due-soon';
            return [
                'contractId'     => $cid,
                'createdAt'      => (string)($c['created_at'] ?? ''),
                'accountCode'    => 'CON-' . $cid,
                'name'           => (string)$c['client_name'],
                'email'          => (string)$c['email'],
                'phone'          => (string)$c['cellphone_number'],
                'propertyAddress'=> $c['property_address'] ?? null,
                'totalPrice'     => $total,
                'paid'           => $paid,
                'balance'        => $balance,
                'terms'          => max(1, (int)($c['installment_terms'] ?? 1)),
                'nextDueDate'    => $next ? (string)$next['dueDate'] : null,
                'nextAmount'     => $next ? (float)$next['amount'] : 0.0,
                'nextType'       => $next ? (string)$next['kind'] : (!empty($schedule['onHold']) ? 'needs_monthly' : 'settled'),
                'status'         => $status,
                'accountClass'   => strtoupper(trim((string)($c['account_class'] ?? ''))),
                'officerId'      => trim((string)($c['officer_id'] ?? '')),
            ];
        };

        $clerks = [];
        $matched = [];
        foreach ($officerRows as $o) {
            $oid = trim((string)$o['id']);
            $matched[$oid] = true;
            $rows = $byClerk[$oid] ?? [];
            $clients = array_map($describe, $rows);

            $portfolio = 0.0; $collected = 0.0; $overdue = 0;
            foreach ($clients as $cl) {
                $portfolio += $cl['totalPrice'];
                $collected += $cl['paid'];
                if ($cl['status'] === 'overdue') $overdue++;
            }
            $clerks[] = [
                'officerId'      => $oid,
                'name'           => (string)$o['full_name'],
                'email'          => (string)$o['email'],
                'officerCode'    => (string)($o['officer_code'] ?? ''),
                'role'           => (string)$o['role'],
                'clientCount'    => count($clients),
                'portfolio'      => round($portfolio, 2),
                'collected'      => round($collected, 2),
                'outstanding'    => round(max(0.0, $portfolio - $collected), 2),
                'collectionRate' => $portfolio > 0 ? round(($collected / $portfolio) * 100, 1) : 0.0,
                'overdueCount'   => $overdue,
                'clients'        => $clients,
            ];
        }

        // Contracts whose officer_id is empty or points at a deleted officer.
        // Surfaced explicitly so a client can never silently vanish from the
        // admin's view.
        $unassignedRows = [];
        foreach ($byClerk as $oid => $rows) {
            if ($oid === '' || !isset($matched[$oid])) $unassignedRows = array_merge($unassignedRows, $rows);
        }
        $unassigned = array_map($describe, $unassignedRows);

        echo json_encode([
            'success'    => true,
            'clerks'     => $clerks,
            'unassigned' => $unassigned,
        ]);
        exit;
    }

    // ---- Staff accounts: add / update / delete clerks (admin only) ----
    if (in_array($action, ['staff_create', 'staff_update', 'staff_delete'], true)) {
        $actorId   = trim((string)($jsonInput['actorId'] ?? ''));
        $actorName = trim((string)($jsonInput['actorName'] ?? ''));

        $actorStmt = $pdo->prepare('SELECT id, full_name, role FROM officers WHERE id = ? LIMIT 1');
        $actorStmt->execute([$actorId]);
        $actor = $actorStmt->fetch();
        if (!$actor || strtolower(trim((string)$actor['role'])) !== 'admin') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Only an administrator can manage staff accounts.']);
            exit;
        }
        if ($actorName === '') $actorName = (string)$actor['full_name'];

        $staffId  = (int)($jsonInput['staffId'] ?? 0);
        $fullName = trim((string)($jsonInput['fullName'] ?? ''));
        $email    = strtolower(trim((string)($jsonInput['email'] ?? '')));
        $password = (string)($jsonInput['password'] ?? '');
        // Code used in the collection Excel's "Collection Officer" column (e.g. AJ).
        $officerCode = strtoupper(trim((string)($jsonInput['officerCode'] ?? '')));

        $findStaff = function (int $id) use ($pdo): ?array {
            $st = $pdo->prepare('SELECT id, full_name, role, email FROM officers WHERE id = ? LIMIT 1');
            $st->execute([$id]);
            $row = $st->fetch();
            return $row ?: null;
        };

        $logStaff = function (string $logAction, ?int $targetId, string $detail) use ($pdo, $actorId, $actorName): void {
            $pdo->prepare(
                'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([$logAction, null, null, null, $actorId, $actorName, $detail]);
        };

        if ($action === 'staff_delete') {
            if ($staffId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'staffId is required.']);
                exit;
            }
            $target = $findStaff($staffId);
            if (!$target) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Clerk account not found.']);
                exit;
            }
            if (strtolower(trim((string)$target['role'])) !== 'clerk') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Only clerk accounts can be deleted.']);
                exit;
            }

            $pdo->beginTransaction();
            try {
                $pdo->prepare('DELETE FROM officers WHERE id = ?')->execute([$staffId]);
                $logStaff('staff.deleted', $staffId, json_encode([
                    'name'  => (string)$target['full_name'],
                    'email' => (string)$target['email'],
                ]));
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }

            echo json_encode([
                'success' => true,
                'message' => (string)$target['full_name'] . '\'s account was deleted and can no longer sign in.',
            ]);
            exit;
        }

        if ($fullName === '' || mb_strlen($fullName) > 100) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Full name is required (max 100 characters).']);
            exit;
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'A valid email address is required.']);
            exit;
        }
        if ($action === 'staff_create' && mb_strlen($password) < 8) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Password must be at least 8 characters.']);
            exit;
        }
        if ($action === 'staff_update' && $password !== '' && mb_strlen($password) < 8) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'The new password must be at least 8 characters.']);
            exit;
        }

        $dupe = $pdo->prepare('SELECT id FROM officers WHERE LOWER(email) = ? AND id <> ? LIMIT 1');
        $dupe->execute([$email, $staffId]);
        if ($dupe->fetch()) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'Another staff account already uses that email address.']);
            exit;
        }
        if ($officerCode !== '' && !preg_match('/^[A-Z0-9][A-Z0-9 .\-]{0,19}$/', $officerCode)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Officer code may use letters, numbers, spaces, dots and dashes (max 20).']);
            exit;
        }
        if ($officerCode !== '') {
            $dupeCode = $pdo->prepare('SELECT full_name FROM officers WHERE UPPER(officer_code) = ? AND id <> ? LIMIT 1');
            $dupeCode->execute([$officerCode, $staffId]);
            if ($other = $dupeCode->fetch()) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Officer code ' . $officerCode . ' is already used by ' . $other['full_name'] . '.']);
                exit;
            }
        }
        $officerCodeValue = $officerCode !== '' ? $officerCode : null;

        if ($action === 'staff_create') {
            $pdo->beginTransaction();
            try {
                $pdo->prepare(
                    'INSERT INTO officers (full_name, role, email, password_hash, must_change_password, officer_code)
                     VALUES (?, ?, ?, ?, 0, ?)'
                )->execute([$fullName, 'clerk', $email, password_hash($password, PASSWORD_DEFAULT), $officerCodeValue]);
                $newId = (int)$pdo->lastInsertId();
                $logStaff('staff.created', $newId, json_encode([
                    'name'  => $fullName,
                    'email' => $email,
                    'role'  => 'clerk',
                ]));
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }

            echo json_encode([
                'success' => true,
                'message' => 'Clerk account created for ' . $fullName . '.',
                'staffId' => $newId,
            ]);
            exit;
        }

        // staff_update
        if ($staffId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'staffId is required.']);
            exit;
        }
        $target = $findStaff($staffId);
        if (!$target) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Clerk account not found.']);
            exit;
        }
        if (strtolower(trim((string)$target['role'])) !== 'clerk') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Only clerk accounts can be edited here.']);
            exit;
        }

        $pdo->beginTransaction();
        try {
            if ($password !== '') {
                $pdo->prepare(
                    'UPDATE officers SET full_name = ?, email = ?, officer_code = ?, password_hash = ?, must_change_password = 0 WHERE id = ?'
                )->execute([$fullName, $email, $officerCodeValue, password_hash($password, PASSWORD_DEFAULT), $staffId]);
            } else {
                $pdo->prepare('UPDATE officers SET full_name = ?, email = ?, officer_code = ? WHERE id = ?')
                    ->execute([$fullName, $email, $officerCodeValue, $staffId]);
            }
            $logStaff('staff.updated', $staffId, json_encode([
                'name'          => $fullName,
                'email'         => $email,
                'officerCode'   => $officerCodeValue,
                'passwordReset' => $password !== '',
            ]));
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        echo json_encode([
            'success' => true,
            'message' => 'Clerk account updated for ' . $fullName . '.',
        ]);
        exit;
    }

    // ---- Assign accounts that have no clerk yet (admin only) ---------
    // Takes a list of contract ids and ONE clerk. Only accounts that are really
    // unassigned (empty officer_id, or an officer_id that no longer exists) are
    // touched; anything that already has a clerk is skipped, so a stale list in
    // the browser can never move somebody else's account.
    if ($action === 'assign_unassigned') {
        $actorId   = trim((string)($jsonInput['actorId'] ?? ''));
        $actorName = trim((string)($jsonInput['actorName'] ?? ''));
        $toOfficer = trim((string)($jsonInput['officerId'] ?? ''));

        $actorStmt = $pdo->prepare('SELECT id, full_name, role FROM officers WHERE id = ? LIMIT 1');
        $actorStmt->execute([$actorId]);
        $actor = $actorStmt->fetch();
        if (!$actor || strtolower(trim((string)$actor['role'])) !== 'admin') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Only an administrator can assign accounts to a clerk.']);
            exit;
        }
        if ($actorName === '') $actorName = (string)$actor['full_name'];

        $ids = [];
        foreach ((array)($jsonInput['contractIds'] ?? []) as $v) {
            $n = (int)$v;
            if ($n > 0) $ids[$n] = $n;
        }
        $ids = array_values($ids);
        if (!$ids || $toOfficer === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose at least one account and a clerk.']);
            exit;
        }
        if (count($ids) > 2000) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Too many accounts at once (max 2000). Assign them in smaller batches.']);
            exit;
        }

        $tStmt = $pdo->prepare('SELECT id, full_name, role FROM officers WHERE id = ? LIMIT 1');
        $tStmt->execute([$toOfficer]);
        $targetOfficer = $tStmt->fetch();
        if (!$targetOfficer || strtolower(trim((string)$targetOfficer['role'])) !== 'clerk') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose a clerk to assign these accounts to.']);
            exit;
        }

        $validOfficers = [];
        foreach ($pdo->query('SELECT id FROM officers') as $o) $validOfficers[trim((string)$o['id'])] = true;

        $assigned = 0;
        $skipped = 0;
        $pdo->beginTransaction();
        try {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $sel = $pdo->prepare('SELECT id, client_name, officer_id FROM contracts WHERE id IN (' . $in . ')');
            $sel->execute($ids);
            $found = [];
            foreach ($sel->fetchAll() as $row) $found[(int)$row['id']] = $row;

            $upd = $pdo->prepare('UPDATE contracts SET officer_id = ? WHERE id = ?');
            $log = $pdo->prepare(
                'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
                 VALUES (?,?,?,?,?,?,?)'
            );
            foreach ($ids as $cid) {
                $row = $found[$cid] ?? null;
                if (!$row) { $skipped++; continue; }
                $cur = trim((string)($row['officer_id'] ?? ''));
                if ($cur !== '' && isset($validOfficers[$cur])) { $skipped++; continue; } // already has a clerk
                $upd->execute([$toOfficer, $cid]);
                $log->execute([
                    'contract.reassigned',
                    $cid,
                    $cur !== '' ? $cur : null,
                    $toOfficer,
                    $actorId !== '' ? $actorId : null,
                    $actorName !== '' ? $actorName : null,
                    json_encode([
                        'client' => (string)$row['client_name'],
                        'from'   => $cur,
                        'to'     => (string)$targetOfficer['full_name'],
                        'bulk'   => true,
                    ]),
                ]);
                $assigned++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $msg = $assigned . ' account' . ($assigned === 1 ? '' : 's') . ' assigned to ' . (string)$targetOfficer['full_name'] . '.';
        if ($skipped > 0) $msg .= ' ' . $skipped . ' skipped (already had a clerk or not found).';
        echo json_encode(['success' => true, 'assigned' => $assigned, 'skipped' => $skipped, 'message' => $msg]);
        exit;
    }

    // ---- Reassign a contract to another clerk ------------------------
    if ($action === 'reassign') {
        $contractId = (int)($jsonInput['contractId'] ?? 0);
        $toOfficer = trim((string)($jsonInput['officerId'] ?? ''));
        $actorId   = trim((string)($jsonInput['actorId'] ?? ''));
        $actorName = trim((string)($jsonInput['actorName'] ?? ''));

        if ($contractId <= 0 || $toOfficer === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'contractId and officerId are required']);
            exit;
        }
        $target = $pdo->prepare('SELECT id, full_name FROM officers WHERE id = ? LIMIT 1');
        $target->execute([$toOfficer]);
        $targetOfficer = $target->fetch();
        if (!$targetOfficer) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'That clerk does not exist']);
            exit;
        }
        $cur = $pdo->prepare('SELECT id, client_name, officer_id FROM contracts WHERE id = ? LIMIT 1');
        $cur->execute([$contractId]);
        $contract = $cur->fetch();
        if (!$contract) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Contract not found']);
            exit;
        }
        $fromOfficer = trim((string)($contract['officer_id'] ?? ''));

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare('UPDATE contracts SET officer_id = ? WHERE id = ?');
            $upd->execute([$toOfficer, $contractId]);
            $pdo->prepare(
                'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([
                'contract.reassigned',
                $contractId,
                $fromOfficer !== '' ? $fromOfficer : null,
                $toOfficer,
                $actorId !== '' ? $actorId : null,
                $actorName !== '' ? $actorName : null,
                json_encode([
                    'client'  => (string)$contract['client_name'],
                    'from'    => $fromOfficer,
                    'to'      => (string)$targetOfficer['full_name'],
                ]),
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        echo json_encode([
            'success' => true,
            'message' => (string)$contract['client_name'] . ' is now assigned to ' . (string)$targetOfficer['full_name'] . '.',
        ]);
        exit;
    }

    if ($action === 'schedule') {
        // ---- Installment schedule for one contract --------------------
        $raw = isset($_GET['contractId']) ? (string)$_GET['contractId'] : '';
        if (!preg_match('/(\d+)/', $raw, $m)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'contractId is required']);
            exit;
        }
        $cid = (int)$m[1];
        $contract = null;
        foreach ($contractRows as $c) if ((int)$c['id'] === $cid) { $contract = $c; break; }
        if (!$contract) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Contract not found']);
            exit;
        }

        // Shared schedule + chronological payment allocation (same code the
        // clerk and client dashboards run), then relabel it into the shape the
        // admin schedule table has always rendered.
        $built = ihc_schedule($contract, $paysByContract[$cid] ?? [], $today);

        $schedule = [];
        foreach ($built['installments'] as $inst) {
            $schedule[] = [
                // Admin numbering has always been 1-based across the whole
                // schedule (Downpayment = 1, amortizations = 2..n+1).
                'no'      => $inst['kind'] === 'downpayment' ? 1 : ((int)$inst['no']) + 1,
                'type'    => $inst['kind'] === 'downpayment' ? 'Downpayment' : 'Monthly Amortization',
                'dueDate' => $inst['dueDate'],
                'amount'  => $inst['amount'],
                'status'  => $inst['status'],
            ];
        }

        echo json_encode([
            'success' => true,
            'contract' => ['id' => 'IHC-' . $cid, 'client' => $contract['client_name']],
            'notification' => $notifStatusOf($latestNotif[$cid] ?? null),
            'schedule' => $schedule,
        ]);
        exit;
    }

    // ---- Excel workbook figures for an imported account ----------------
    // Shared by action=dues and action=portfolio_report so the cards, the
    // Clients-due list and the six-month collections chart always agree.
    //
    // Excel-style figures (match the collection workbook's header row):
    //   actualDue = scheduled amounts falling in the period,
    //   arrears   = unpaid from before the period, as of its first day
    //               (payments dated before the period only),
    //   collected = cash received in the period (payments.amount).
    // For an imported account, its cutoff month uses the Excel's own
    // "Actual due <Month>" / "ARREARS" values when the period covers it.
    $excelCut = function (array $c): ?array {
        if (empty($c['is_legacy']) || empty($c['opening_balance_as_of'])) return null;
        $L = json_decode((string)($c['legacy_data'] ?? ''), true);
        if (!is_array($L)) return null;
        $first = substr((string)$c['opening_balance_as_of'], 0, 7) . '-01';
        $label = 'ACTUAL DUE ' . strtoupper(date('F', strtotime($first)));
        $due = null; $arr = null; $seen = false;
        foreach ($L as $key => $v) {
            $K = strtoupper(trim((string)$key));
            if (!$seen) { if ($K === $label) { $seen = true; $due = $v; } continue; }
            if (strpos($K, 'ARREARS') === 0) { $arr = $v; break; }
        }
        if (!$seen) return null;
        $n = fn($x) => is_numeric($x = preg_replace('/[^0-9.\-]/', '', (string)$x)) ? (float)$x : 0.0;
        // The Excel due falls on the account's due day in that month, so a
        // week/half-month view adds up to the whole month.
        $day = (int)$n($L['Due Date'] ?? 0) ?: (int)substr((string)($c['start_date'] ?? ''), 8, 2) ?: 1;
        $last = date('Y-m-t', strtotime($first));
        $dueDate = substr($first, 0, 8) . sprintf('%02d', min($day, (int)substr($last, 8, 2)));
        return ['first' => $first, 'last' => $last, 'due' => $n($due), 'arrears' => $n($arr), 'dueDate' => $dueDate];
    };

    // Data window of an imported account: the workbook month it was
    // imported as of (`opening_balance_as_of`). The report only has real
    // data for that month (the Excel's own figures) plus older months that
    // were kept as `legacy_month_snapshots` and any cash actually posted.
    // Schedule rows outside the window are the import's reconstructed
    // projections, so they are NOT dues: months before it are arrears
    // placeholders and months after it (e.g. December 2026 when the last
    // workbook is November) must show zero until a newer workbook exists.
    // Non-imported contracts have no window and keep their live schedule.
    $dataWindow = function (array $c): ?array {
        if (empty($c['is_legacy']) || empty($c['opening_balance_as_of'])) return null;
        $first = substr((string)$c['opening_balance_as_of'], 0, 7) . '-01';
        return ['first' => $first, 'last' => date('Y-m-t', strtotime($first))];
    };

    // The workbook's own "AR Balance as of <Month> <Year>" cell (opening
    // receivable balance for the account at its import cutoff). This is the
    // "still unpaid" figure the collection workbook uses: the total balance
    // carried into the month, before that month's due and collections.
    $excelAr = function (array $c): ?float {
        if (empty($c['is_legacy']) || empty($c['opening_balance_as_of'])) return null;
        $L = json_decode((string)($c['legacy_data'] ?? ''), true);
        if (!is_array($L)) return null;
        $n = fn($x) => is_numeric($x = preg_replace('/[^0-9.\-]/', '', (string)$x)) ? (float)$x : 0.0;
        // Prefer the block for the account's own cutoff month — a workbook can
        // carry several generations (e.g. a November and a December block) and
        // the cutoff one is the balance the report starts from.
        $want = 'AR BALANCE AS OF ' . strtoupper(date('F Y', strtotime((string)$c['opening_balance_as_of'])));
        $fallback = null;
        foreach ($L as $key => $v) {
            $K = strtoupper(trim((string)$key));
            if (strpos($K, 'AR BALANCE AS OF') !== 0) continue;
            if ($K === $want) return $n($v);
            if ($fallback === null) $fallback = $v;
        }
        return $fallback === null ? null : $n($fallback);
    };

    // ---- Dues & performance: who is due this week / month -------------
    // GET ?action=dues&period=week|month|custom[&from=&to=][&officerId=][&includeOverdue=1]
    //        [&phase=][&perf=][&q=][&unpaidOnly=1]
    // Rows are the UNPAID installments falling in the period (straight from
    // ihc_schedule(), so a payment posted anywhere makes its row disappear),
    // optionally plus older unpaid ones. Each row carries the client's payment
    // performance; `clerks` summarises the period per collection officer.
    // phase / perf / q / unpaidOnly narrow the SET OF ACCOUNTS the report
    // covers, so every card figure (money AND account counts) follows them.
    // Returns account counts: `stillUnpaidCount` (unique accounts with an
    // unpaid balance) and `unpaidAccountCount` (unique accounts listed).
    if ($action === 'dues') {
        $period = (string)($_GET['period'] ?? 'week');
        $todayD = new DateTimeImmutable($today);
        if ($period === 'month') {
            $from = $todayD->format('Y-m-01');
            $to = $todayD->format('Y-m-t');
        } elseif ($period === 'custom') {
            $from = (string)($_GET['from'] ?? '');
            $to = (string)($_GET['to'] ?? '');
            $okDate = fn($d) => ($x = DateTimeImmutable::createFromFormat('!Y-m-d', $d)) && $x->format('Y-m-d') === $d;
            if (!$okDate($from) || !$okDate($to) || $from > $to) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Choose a valid From and To date.']);
                exit;
            }
        } else {
            $period = 'week'; // Monday – Sunday of the current week
            $monday = $todayD->modify('-' . ((int)$todayD->format('N') - 1) . ' days');
            $from = $monday->format('Y-m-d');
            $to = $monday->modify('+6 days')->format('Y-m-d');
        }
        $officerFilter = trim((string)($_GET['officerId'] ?? ''));
        $includeOverdue = (string)($_GET['includeOverdue'] ?? '0') === '1';
        // Extra report filters. Each one narrows the SET OF ACCOUNTS the report
        // covers, so every card figure (amounts and account counts) follows it.
        $phaseFilter  = trim((string)($_GET['phase'] ?? ''));      // '' = all, '__none__' = no phase
        if ($phaseFilter !== '' && $phaseFilter !== '__none__') $phaseFilter = mb_strtoupper($phaseFilter);
        $perfFilter   = trim((string)($_GET['perf'] ?? ''));       // '' = all, else Good|Fair|Poor|New
        $qFilter      = trim((string)($_GET['q'] ?? ''));          // free text (client / code / property)
        $unpaidOnly   = (string)($_GET['unpaidOnly'] ?? '0') === '1'; // only accounts that still owe
        $activeOnly   = (string)($_GET['status'] ?? '') === 'active';   // only ACTIVE accounts (see ihc_is_active_account)

        $rows = [];
        $clerks = [];
        $totals = ['dueCount' => 0, 'dueAmount' => 0.0, 'paidCount' => 0, 'paidAmount' => 0.0,
                   'unpaidCount' => 0, 'unpaidAmount' => 0.0, 'carriedCount' => 0, 'carriedAmount' => 0.0,
                   'expectedCount' => 0, 'expectedAmount' => 0.0, 'needsMonthlyCount' => 0, 'needsMonthlyBalance' => 0.0,
                   'actualDue' => 0.0, 'arrears' => 0.0, 'totalDue' => 0.0, 'collected' => 0.0, 'stillUnpaid' => 0.0,
                   'outstanding' => 0.0, 'collectedCount' => 0,
                   'stillUnpaidCount' => 0, 'outstandingCount' => 0, 'unpaidAccountCount' => 0];

        // ---- Property phase per account -------------------------------
        // contracts.project_phase is the account's own phase; when it is empty
        // the phase of the linked property unit is used instead. The list of
        // phases is built from ALL accounts so the dropdown never loses an
        // option when a phase filter is on.
        $unitPhase = [];
        try {
            foreach ($pdo->query("SELECT display_label, phase FROM property_units WHERE phase IS NOT NULL AND TRIM(phase) <> ''") as $u) {
                $unitPhase[(string)$u['display_label']] = trim((string)$u['phase']);
            }
        } catch (Throwable $e) { /* units are optional */ }
        $phaseOf = [];        // contract id  -> phase
        $phaseByLegacy = [];  // legacy code  -> phase (for month snapshots)
        $phaseSet = [];
        foreach ($contractRows as $c) {
            $ph = trim((string)($c['project_phase'] ?? ''));
            if ($ph === '') $ph = $unitPhase[(string)($c['property_address'] ?? '')] ?? '';
            $ph = $ph === '' ? '' : mb_strtoupper($ph);   // the sheet mixes cases ('2A' / '2a')
            $phaseOf[(int)$c['id']] = $ph;
            $lc = trim((string)($c['legacy_code'] ?? ''));
            if ($lc !== '') $phaseByLegacy[$lc] = $ph;
            if ($ph !== '') $phaseSet[$ph] = true;
        }
        $phases = array_keys($phaseSet);
        sort($phases, SORT_NATURAL | SORT_FLAG_CASE);

        // Account keys used to count an account once, however many rows or
        // workbook months contribute to it.
        $balanceKeys = [];        // global: accounts with an unpaid balance
        $outstandingKeys = [];    // global: accounts with a total outstanding balance
        $allAcctKeys = [];     // lahat ng accounts
        $clerkAcctKeys = [];   // accounts bawat clerk
        $clerkBalanceKeys = [];   // per clerk
        $clerkOutstandingKeys = []; // per clerk
        $viewKeys = [];           // global: accounts listed in the table
        $clerkViewKeys = [];      // per clerk
        $accounts = [];           // account detail behind every period card
        $cashSurplus = [];        // account key => period cash not used by its schedule

        foreach ($contractRows as $c) {
            $oid = trim((string)($c['officer_id'] ?? ''));
            if ($officerFilter !== '' && $oid !== $officerFilter) continue;
            $cid = (int)$c['id'];
            $built = ihc_schedule($c, $paysByContract[$cid] ?? [], $today);

            // Client performance from the installments already due.
            $onTime = 0; $late = 0; $missed = 0;
            foreach ($built['installments'] as $inst) {
                if ($inst['amount'] <= 0.009 || $inst['dueDate'] > $today) continue;
                if ($inst['paid']) {
                    if ($inst['payDate'] !== null && $inst['payDate'] <= $inst['dueDate']) $onTime++; else $late++;
                } elseif ($inst['dueDate'] < $today) {
                    $missed++;
                }
            }
            $considered = $onTime + $late + $missed;
            $rate = $considered > 0 ? round($onTime / $considered * 100) : null;
            if ($considered === 0) $label = 'New';
            elseif ($missed >= 2 || $rate < 50) $label = 'Poor';
            elseif ($missed === 0 && $rate >= 90) $label = 'Good';
            else $label = 'Fair';
            $perf = ['label' => $label, 'onTimeRate' => $rate, 'onTime' => $onTime, 'late' => $late, 'missed' => $missed];

            // ---- Report filters (they narrow the set of accounts) ------
            $ph = $phaseOf[$cid] ?? '';
            if ($phaseFilter !== '') {
                if ($phaseFilter === '__none__') { if ($ph !== '') continue; }
                elseif ($ph !== $phaseFilter) continue;
            }
            if ($perfFilter !== '' && $label !== $perfFilter) continue;
            if ($activeOnly && !ihc_is_active_account($c)) continue;
            // "Filter unpaid": only accounts that still owe something overdue.
            if ($unpaidOnly && $missed < 1) continue;
            if ($qFilter !== '') {
                $hay = mb_strtolower(trim((string)$c['client_name']) . ' ' . 'con-' . $cid . ' ' . mb_strtolower(trim((string)($c['legacy_code'] ?? ''))) . ' ' . mb_strtolower(trim((string)($c['property_address'] ?? ''))));
                if (strpos($hay, mb_strtolower($qFilter)) === false) continue;
            }

            $clerkKey = $oid !== '' ? $oid : '—';
            if (!isset($clerks[$clerkKey])) {
                $clerks[$clerkKey] = ['officerId' => $oid, 'name' => (string)($c['clerk_name'] ?? '') ?: 'Unassigned',
                    'dueCount' => 0, 'dueAmount' => 0.0, 'paidCount' => 0, 'paidAmount' => 0.0,
                    'unpaidCount' => 0, 'unpaidAmount' => 0.0, 'carriedCount' => 0, 'carriedAmount' => 0.0,
                    'expectedCount' => 0, 'expectedAmount' => 0.0, 'needsMonthlyCount' => 0, 'needsMonthlyBalance' => 0.0,
                    'actualDue' => 0.0, 'arrears' => 0.0, 'totalDue' => 0.0, 'collected' => 0.0, 'stillUnpaid' => 0.0,
                    'outstanding' => 0.0, 'collectedCount' => 0,
                    'stillUnpaidCount' => 0, 'outstandingCount' => 0, 'unpaidAccountCount' => 0];
            }
            $k = &$clerks[$clerkKey];
            $allAcctKeys['C:' . $cid] = true;
            $clerkAcctKeys[$clerkKey]['C:' . $cid] = true;

            // Excel-style due / arrears / collected for this contract.
            $allPays = $paysByContract[$cid] ?? [];
            $atStart = ihc_schedule($c, array_values(array_filter($allPays, fn($p) => (string)($p['date'] ?? '') < $from)), $from);
            $cDue = 0.0; $cArr = 0.0; $cutDue = 0.0;
            $cut = $excelCut($c);
            $win = $dataWindow($c);
            foreach ($atStart['installments'] as $inst) {
                $d = (string)$inst['dueDate'];
                if ($d >= $from && $d <= $to) {
                    $cDue += $inst['amount'];
                    if ($cut && $d >= $cut['first'] && $d <= $cut['last']) $cutDue += $inst['amount'];
                } elseif ($d < $from) {
                    $cArr += max(0.0, $inst['amount'] - $inst['paidAmount']);
                }
            }
            // Cutoff month: the schedule rows in it are replaced by the Excel's
            // own "Actual due <Month>", counted on the account's due date.
            if ($cut) {
                $cDue -= $cutDue;
                if ($cut['dueDate'] >= $from && $cut['dueDate'] <= $to) $cDue += $cut['due'];
            }
            if ($cut && $from === $cut['first']) $cArr = $cut['arrears'];
            // Outside the workbook window the schedule rows are only the
            // import's own projections: months before it are arrears
            // placeholders (legacy_month_snapshots supply those) and months
            // after it have no workbook yet — both count as zero, so a
            // December 2026 view of a November workbook is empty until the
            // next workbook (or snapshot) is imported. Cash posted in the
            // period still counts as collected.
            if ($win) {
                foreach ($atStart['installments'] as $inst) {
                    $d = (string)$inst['dueDate'];
                    if ($d >= $from && $d <= $to && ($d < $win['first'] || $d > $win['last'])) $cDue -= $inst['amount'];
                }
                if ($from < $win['first'] || $from > $win['last']) $cArr = 0.0;
            }
            $cCol = 0.0;
            foreach ($allPays as $p) {
                $pd = (string)($p['date'] ?? '');
                if ($pd >= $from && $pd <= $to) $cCol += (float)($p['cash'] ?? $p['amount'] ?? 0);
            }
            $cUnpaid = max(0.0, $cDue + $cArr - $cCol);
            // Total "still unpaid" exactly like the collection workbook: the
            // account's AR balance as of its cutoff, plus this period's actual
            // due, less the cash collected in the period. For a live
            // (non-imported) account fall back to the contract balance less
            // payments received up to the end of the period.
            $cAr = $excelAr($c);
            if ($cAr !== null) {
                // AR balance already includes the overdue portion, so arrears
                // is NOT added again — Excel's own total unpaid is
                // AR balance + this month's actual due − collected.
                $cOutstanding = max(0.0, $cAr + $cDue - $cCol);
            } else {
                $paidToDate = 0.0;
                foreach ($allPays as $p) {
                    if ((string)($p['date'] ?? '') <= $to) $paidToDate += (float)($p['cash'] ?? $p['amount'] ?? 0);
                }
                $cOutstanding = max(0.0, (float)($c['total_contract_price'] ?? 0) - $paidToDate);
            }
            // Only the workbook that covers this period describes its total
            // receivables. Older/newer import generations are excluded so the
            // same account is never counted twice in one period's total.
            if ($win && ($to < $win['first'] || $from > $win['last'])) $cOutstanding = 0.0;
            // Cash left over is credited against the same account's workbook
            // month below (a month kept in legacy_month_snapshots when the
            // account's balance moved to a newer Excel month).
            $cashSurplus['C:' . $cid] = max(0.0, $cCol - $cDue - $cArr);
            // An account counts once, no matter how many installments or
            // workbook months land on it.
            if ($cUnpaid > 0.009) {
                $balanceKeys['C:' . $cid] = true;
                $clerkBalanceKeys[$clerkKey]['C:' . $cid] = true;
            }
            if ($cOutstanding > 0.009) {
                $outstandingKeys['C:' . $cid] = true;
                $clerkOutstandingKeys[$clerkKey]['C:' . $cid] = true;
            }
            // Detail of the account for the "Still unpaid" list (the modal).
            $akey = 'C:' . $cid;
            if (!isset($accounts[$akey])) {
                $accounts[$akey] = [
                    'key' => $akey, 'contractId' => $cid, 'accountCode' => 'CON-' . $cid,
                    'legacyCode' => (string)($c['legacy_code'] ?? ''), 'client' => (string)$c['client_name'],
                    'property' => (string)($c['property_address'] ?? ''), 'phase' => $ph,
                    'officerId' => $oid, 'clerk' => (string)($c['clerk_name'] ?? '') ?: 'Unassigned',
                    'performance' => $perf['label'],
                    'due' => 0.0, 'arrears' => 0.0, 'total' => 0.0, 'collected' => 0.0, 'balance' => 0.0,
                    'outstanding' => 0.0,
                    'expected' => 0.0, 'needsMonthly' => 0.0,
                    'installments' => 0, 'oldestDue' => null, 'lastPayment' => null,
                ];
            }
            $accounts[$akey]['due'] += $cDue;
            $accounts[$akey]['arrears'] += $cArr;
            $accounts[$akey]['total'] += $cDue + $cArr;
            $accounts[$akey]['collected'] += $cCol;
            $accounts[$akey]['balance'] += $cUnpaid;
            $accounts[$akey]['outstanding'] += $cOutstanding;
            foreach ($allPays as $p) {
                $pd = (string)($p['date'] ?? '');
                if ($pd !== '' && ($accounts[$akey]['lastPayment'] === null || $pd > $accounts[$akey]['lastPayment'])) {
                    $accounts[$akey]['lastPayment'] = $pd;
                }
            }
            foreach ([&$k, &$totals] as &$acc) {
                $acc['actualDue'] += $cDue; $acc['arrears'] += $cArr; $acc['totalDue'] += $cDue + $cArr;
                $acc['collected'] += $cCol; $acc['stillUnpaid'] += $cUnpaid; $acc['outstanding'] += $cOutstanding;
                if ($cCol > 0.009) $acc['collectedCount']++;
            }
            unset($acc);

            // Expected (Excel projection): the monthly amounts from the collection
            // The "Projected Annual Collections" card is annual, NOT limited to
            // the report period: sum every legacy_projection month in the
            // period's year (JAN..DEC, and any "<MONTH> PROJECTION" columns the
            // importer compiled) and count each account once. A period filter
            // here would show ₱0 in any month without projections (e.g. a
            // November-only workbook viewed in December).
            // Floating = the workbook's AR balance for accounts with NO actual
            // due in the cutoff month (the Excel's own "floating" column is
            // exactly SUM(AR balance WHERE Actual due = 0)). An account that
            // has a due this month belongs in the dues list, even if its
            // monthly column is blank, so it must not be counted here too.
            $floating = 0.0;
            if (!empty($c['is_legacy']) && !empty($c['opening_balance_as_of'])) {
                $inThisWorkbook = !$win || ($to >= $win['first'] && $from <= $win['last']);
                if ($inThisWorkbook && $cut && $cut['due'] <= 0.009 && $cAr !== null) $floating = max(0.0, (float)$cAr);
            } elseif (!empty($c['needs_monthly'])) {
                $floating = max(0.0, (float)$c['total_contract_price'] - max(0.0, (float)($c['discount_amount'] ?? 0)));
            }
            if ($floating > 0.009) {
                $k['needsMonthlyCount']++; $totals['needsMonthlyCount']++;
            }
            $k['needsMonthlyBalance'] += $floating; $totals['needsMonthlyBalance'] += $floating;
            $accounts[$akey]['needsMonthly'] += $floating;
            $proj = json_decode((string)($c['legacy_projection'] ?? ''), true);
            if (is_array($proj) && $proj) {
                $projYear = substr($to, 0, 4);
                $accountExpected = 0.0;
                foreach ($proj as $ym => $amt) {
                    $amt = (float)$amt;
                    if ($amt <= 0.009 || !preg_match('/^(\d{4})-(\d{2})$/', (string)$ym, $pm)) continue;
                    if ((string)$pm[1] !== $projYear) continue;
                    $accountExpected += $amt;
                }
                if ($accountExpected > 0.009) {
                    $k['expectedCount']++; $k['expectedAmount'] += $accountExpected;
                    $totals['expectedCount']++; $totals['expectedAmount'] += $accountExpected;
                    $accounts[$akey]['expected'] += $accountExpected;
                }
            }

            foreach ($built['installments'] as $inst) {
                if ($inst['amount'] <= 0.009) continue;
                $due = (string)$inst['dueDate'];
                $inPeriod = $due >= $from && $due <= $to;
                $remaining = round(max(0.0, $inst['amount'] - $inst['paidAmount']), 2);
                // Imported accounts only have real dues inside their workbook
                // window: rows outside it are the import's own projections, so
                // a period after the workbook month (December 2026 of a
                // November import) lists nothing.
                $inWin = $win === null || ($due >= $win['first'] && $due <= $win['last']);
                // "From earlier" rows may only reach back into the window while
                // the period still touches it — otherwise a December view would
                // drag November's unpaid rows back in.
                $carryGate = $win === null || $from <= $win['last'];

                if ($inPeriod && $inWin) {
                    $k['dueCount']++; $k['dueAmount'] += $inst['amount'];
                    $totals['dueCount']++; $totals['dueAmount'] += $inst['amount'];
                    if ($inst['paid']) {
                        $k['paidCount']++; $k['paidAmount'] += $inst['amount'];
                        $totals['paidCount']++; $totals['paidAmount'] += $inst['amount'];
                    } else {
                        // a partial payment still counts toward collected money
                        $k['paidAmount'] += $inst['paidAmount']; $totals['paidAmount'] += $inst['paidAmount'];
                        $k['unpaidCount']++; $k['unpaidAmount'] += $remaining;
                        $totals['unpaidCount']++; $totals['unpaidAmount'] += $remaining;
                    }
                } elseif ($carryGate && $inWin && !$inst['paid'] && $due < $from) {
                    $k['carriedCount']++; $k['carriedAmount'] += $remaining;
                    $totals['carriedCount']++; $totals['carriedAmount'] += $remaining;
                }

                $show = !$inst['paid'] && $inWin && ($inPeriod || ($includeOverdue && $due < $from && $carryGate));
                // "Filter unpaid" keeps only what is already overdue.
                if ($unpaidOnly) $show = !$inst['paid'] && $inWin && $carryGate && ($due < $today || ($includeOverdue && $due < $from));
                if (!$show) continue;
                $daysOverdue = $due < $today ? (int)((strtotime($today) - strtotime($due)) / 86400) : 0;
                // Accounts listed in the table (each one counted once).
                $viewKeys['C:' . $cid] = true;
                $clerkViewKeys[$clerkKey]['C:' . $cid] = true;
                if (isset($accounts[$akey])) {
                    $accounts[$akey]['installments']++;
                    if ($accounts[$akey]['oldestDue'] === null || $due < $accounts[$akey]['oldestDue']) {
                        $accounts[$akey]['oldestDue'] = $due;
                    }
                }
                $rows[] = [
                    'contractId' => $cid,
                    'accountCode' => 'CON-' . $cid,
                    'legacyCode' => $c['legacy_code'] ?? null,
                    'client' => (string)$c['client_name'],
                    'phone' => (string)$c['cellphone_number'],
                    'email' => (string)$c['email'],
                    'property' => (string)($c['property_address'] ?? ''),
                    'phase' => $ph,
                    'officerId' => $oid,
                    'clerk' => (string)($c['clerk_name'] ?? '') ?: 'Unassigned',
                    'installment' => $inst['kind'] === 'downpayment' ? 'Downpayment' : 'Installment #' . $inst['no'],
                    'dueDate' => $due,
                    'amountDue' => $remaining,
                    'fullAmount' => round($inst['amount'], 2),
                    'partial' => $inst['paidAmount'] > 0.009,
                    'status' => $due < $today ? 'overdue' : ($due === $today ? 'due-today' : 'upcoming'),
                    'daysOverdue' => $daysOverdue,
                    'carried' => !$inPeriod,
                    'performance' => $perf,
                ];
            }
            unset($k);
        }

        // Older workbook months (legacy_month_snapshots, e.g. October when the
        // accounts were imported as of November), including accounts no longer
        // in the system, so those months equal the Excel.
        try {
            ihc_ensure_month_snapshots($pdo);
            $snap = $pdo->prepare(
                'SELECT s.*, o.full_name FROM legacy_month_snapshots s LEFT JOIN officers o ON o.id = s.officer_id
                 WHERE (s.due_date BETWEEN ? AND ?) OR (s.pay_date BETWEEN ? AND ?) OR s.month = ?'
            );
            $snap->execute([$from, $to, $from, $to, substr($from, 0, 7)]);
            foreach ($snap->fetchAll() as $s) {
                $oid = trim((string)$s['officer_id']);
                if ($officerFilter !== '' && $oid !== $officerFilter) continue;
                // A workbook month has no payment history, so it cannot answer
                // the performance filter; its phase comes from the account.
                if ($perfFilter !== '') continue;
                if ($activeOnly) {
                    // Workbook months of accounts no longer in the system cannot be classified.
                    if ($s['contract_id'] === null || $s['contract_id'] === '' || !isset($activeIds[(int)$s['contract_id']])) continue;
                }
                if ($qFilter !== '') {
                    $hay = mb_strtolower(trim((string)$s['client_name']) . ' ' . trim((string)($s['legacy_code'] ?? '')) . ' ' . mb_strtolower(trim((string)($s['property'] ?? ''))));
                    if (strpos($hay, mb_strtolower($qFilter)) === false) continue;
                }
                // The phase of the account this workbook month belongs to.
                $sph = '';
                if ($s['contract_id'] !== null && isset($phaseOf[(int)$s['contract_id']])) $sph = $phaseOf[(int)$s['contract_id']];
                elseif (trim((string)($s['legacy_code'] ?? '')) !== '') $sph = $phaseByLegacy[trim((string)$s['legacy_code'])] ?? '';
                if ($phaseFilter !== '') {
                    if ($phaseFilter === '__none__') { if ($sph !== '') continue; }
                    elseif ($sph !== $phaseFilter) continue;
                }
                $sDue = ((string)$s['due_date'] >= $from && (string)$s['due_date'] <= $to) ? (float)$s['actual_due'] : 0.0;
                $sArr = ($s['month'] . '-01' === $from) ? (float)$s['arrears'] : 0.0;
                $sCol = ($s['pay_date'] !== null && (string)$s['pay_date'] >= $from && (string)$s['pay_date'] <= $to) ? (float)$s['collected'] : 0.0;
                // Whole month with its arrears counted: use the Excel's own Total Due cell.
                $wholeMonth = $s['month'] . '-01' === $from && $to >= date('Y-m-t', strtotime($s['month'] . '-01'));
                $sTot = ($wholeMonth && $s['total_due'] !== null) ? (float)$s['total_due'] : $sDue + $sArr;
                if ($sDue == 0.0 && $sArr == 0.0 && $sCol == 0.0 && $sTot == 0.0) continue;
                $clerkKey = $oid !== '' ? $oid : '—';
                if (!isset($clerks[$clerkKey])) {
                    $clerks[$clerkKey] = ['officerId' => $oid, 'name' => (string)($s['full_name'] ?? '') ?: 'Unassigned',
                        'dueCount' => 0, 'dueAmount' => 0.0, 'paidCount' => 0, 'paidAmount' => 0.0,
                        'unpaidCount' => 0, 'unpaidAmount' => 0.0, 'carriedCount' => 0, 'carriedAmount' => 0.0,
                        'expectedCount' => 0, 'expectedAmount' => 0.0, 'needsMonthlyCount' => 0, 'needsMonthlyBalance' => 0.0,
                        'actualDue' => 0.0, 'arrears' => 0.0, 'totalDue' => 0.0, 'collected' => 0.0, 'stillUnpaid' => 0.0,
                        'outstanding' => 0.0, 'collectedCount' => 0,
                        'stillUnpaidCount' => 0, 'outstandingCount' => 0, 'unpaidAccountCount' => 0];
                }
                // The account key is shared with the accounts loop, so an
                // account is never counted twice.
                $sKey = ($s['contract_id'] !== null && $s['contract_id'] !== '')
                    ? 'C:' . (int)$s['contract_id']
                    : 'L:' . trim((string)($s['legacy_code'] ?? '')) . '#' . $s['month'];
                $sUnpaid = max(0.0, $sTot - $sCol);
                $credit = min($sUnpaid, $cashSurplus[$sKey] ?? 0.0);
                if ($credit > 0) { $sUnpaid -= $credit; $cashSurplus[$sKey] -= $credit; }
                if ($sUnpaid > 0.009) {
                    $balanceKeys[$sKey] = true;
                    $clerkBalanceKeys[$clerkKey][$sKey] = true;
                }
                if (!isset($accounts[$sKey])) {
                    $accounts[$sKey] = [
                        'key' => $sKey,
                        'contractId' => ($s['contract_id'] !== null && $s['contract_id'] !== '') ? (int)$s['contract_id'] : null,
                        'accountCode' => ($s['contract_id'] !== null && $s['contract_id'] !== '') ? 'CON-' . (int)$s['contract_id'] : (string)($s['legacy_code'] ?? '—'),
                        'legacyCode' => (string)($s['legacy_code'] ?? ''), 'client' => (string)$s['client_name'],
                        'property' => (string)($s['property'] ?? ''),
                        'phase' => $sph,
                        'officerId' => $oid, 'clerk' => (string)($s['full_name'] ?? '') ?: 'Unassigned',
                        'performance' => '—',
                        'due' => 0.0, 'arrears' => 0.0, 'total' => 0.0, 'collected' => 0.0, 'balance' => 0.0,
                        'outstanding' => 0.0,
                        'expected' => 0.0, 'needsMonthly' => 0.0,
                        'installments' => 0, 'oldestDue' => null, 'lastPayment' => null,
                    ];
                }
                $accounts[$sKey]['due'] += $sDue;
                $accounts[$sKey]['arrears'] += $sArr;
                $accounts[$sKey]['total'] += $sTot;
                $accounts[$sKey]['collected'] += $sCol;
                $accounts[$sKey]['balance'] += $sUnpaid;
                if ((string)($s['due_date'] ?? '') !== '' && ($accounts[$sKey]['oldestDue'] === null || (string)$s['due_date'] < $accounts[$sKey]['oldestDue'])) {
                    $accounts[$sKey]['oldestDue'] = (string)$s['due_date'];
                }
                foreach ([$clerkKey, null] as $target) {
                    if ($target === null) $acc = &$totals; else $acc = &$clerks[$target];
                    $acc['actualDue'] += $sDue; $acc['arrears'] += $sArr; $acc['totalDue'] += $sTot;
                    $acc['collected'] += $sCol; $acc['stillUnpaid'] += $sUnpaid;
                    if ($sCol > 0.009) $acc['collectedCount']++;
                    unset($acc);
                }
            }
        } catch (Throwable $e) { /* history is optional */ }

        usort($rows, fn($a, $b) => [$a['dueDate'], $a['client']] <=> [$b['dueDate'], $b['client']]);
        // With "include overdue from earlier", the older unpaid installments
        // become part of what is due in the period: they are added to Due and
        // Still unpaid, and the collection rate is measured against the total.
        // periodDue* keep the period-only figures for reference.
        $finish = function (array $t) use ($includeOverdue): array {
            foreach (['dueAmount', 'paidAmount', 'unpaidAmount', 'carriedAmount', 'expectedAmount', 'actualDue', 'arrears', 'totalDue', 'collected', 'stillUnpaid', 'outstanding', 'needsMonthlyBalance'] as $f) $t[$f] = round($t[$f], 2);
            $t['collectedRate'] = $t['totalDue'] > 0 ? round(min(100, $t['collected'] / $t['totalDue'] * 100), 1) : null;
            $t['periodDueCount'] = $t['dueCount'];
            $t['periodDueAmount'] = $t['dueAmount'];
            if ($includeOverdue) {
                $t['dueCount'] += $t['carriedCount'];
                $t['dueAmount'] = round($t['dueAmount'] + $t['carriedAmount'], 2);
                $t['unpaidCount'] += $t['carriedCount'];
                $t['unpaidAmount'] = round($t['unpaidAmount'] + $t['carriedAmount'], 2);
            }
            $t['collectionRate'] = $t['dueAmount'] > 0 ? round(min(100, $t['paidAmount'] / $t['dueAmount'] * 100), 1) : null;
            $t['includesOverdue'] = $includeOverdue;
            return $t;
        };
        $clerkList = array_map($finish, array_values($clerks));
        usort($clerkList, fn($a, $b) => strcmp($a['name'], $b['name']));
        $totals = $finish($totals);

        // ---- Account counts -------------------------------------------
        // stillUnpaidCount = unique accounts with an unpaid balance (the
        // accounts the "Still unpaid" money belongs to).
        // unpaidAccountCount = unique accounts listed in the table.
        $totals['stillUnpaidCount'] = count($balanceKeys);
        $totals['outstandingCount'] = count($outstandingKeys);
        $totals['unpaidAccountCount'] = count($viewKeys);
        $totals['accountCount'] = count($allAcctKeys);
        foreach ($clerkList as $i => $cl) {
    $ck = (string)$cl['officerId'] !== '' ? (string)$cl['officerId'] : '-';
    $clerkList[$i]['accountCount'] = count($clerkAcctKeys[$ck] ?? []);
    $clerkList[$i]['stillUnpaidCount'] = count($clerkBalanceKeys[$ck] ?? []);
    $clerkList[$i]['outstandingCount'] = count($clerkOutstandingKeys[$ck] ?? []);
    $clerkList[$i]['unpaidAccountCount'] = count($clerkViewKeys[$ck] ?? []);
}

        // The accounts behind the "Still unpaid" money: one row per account,
        // biggest balance first. This is what the card's modal lists.
        $accountList = [];
        foreach ($accounts as $a) {
            if ((float)$a['outstanding'] <= 0.009) continue;
            foreach (['due', 'arrears', 'collected', 'balance', 'outstanding'] as $f) $a[$f] = round((float)$a[$f], 2);
            $accountList[] = $a;
        }
        usort($accountList, function ($x, $y) {
            if ($x['outstanding'] !== $y['outstanding']) return $y['outstanding'] <=> $x['outstanding'];
            return strcasecmp((string)$x['client'], (string)$y['client']);
        });

        // All filtered accounts are needed by the total-accounts modal, including
        // accounts with no activity in the selected report period.
        $allAccountDetails = [];
        $accountDetails = [];
        foreach ($accounts as $a) {
            foreach (['due', 'arrears', 'total', 'collected', 'balance', 'outstanding', 'expected', 'needsMonthly'] as $f) {
                $a[$f] = round((float)$a[$f], 2);
            }
            $allAccountDetails[] = $a;
            $active = false;
            foreach (['due', 'arrears', 'total', 'collected', 'balance', 'outstanding', 'expected', 'needsMonthly'] as $f) {
                if ($a[$f] > 0.009) { $active = true; break; }
            }
            if ($active) $accountDetails[] = $a;
        }
        usort($accountDetails, function ($x, $y) {
            if ($x['outstanding'] !== $y['outstanding']) return $y['outstanding'] <=> $x['outstanding'];
            return strcasecmp((string)$x['client'], (string)$y['client']);
        });

        echo json_encode([
            'success' => true,
            'today' => $today,
            'period' => ['type' => $period, 'from' => $from, 'to' => $to],
            'activeAccounts' => count(array_filter($contractRows, fn($c) => isset($activeIds[(int)$c['id']]) && ($officerFilter === '' || trim((string)($c['officer_id'] ?? '')) === $officerFilter))),
            'filters' => ['phase' => $phaseFilter, 'perf' => $perfFilter, 'q' => $qFilter,
                          'activeOnly' => $activeOnly, 'unpaidOnly' => $unpaidOnly, 'includeOverdue' => $includeOverdue],
            'phases' => $phases,
            'totals' => $totals,
            'clerks' => $clerkList,
            'rows' => $rows,
            'accounts' => $accountList,
            'allAccounts' => $allAccountDetails,
            'accountDetails' => $accountDetails,
        ]);
        exit;
    }

    // ---- Portfolio report: aging + monthly collections + collection log ----
    // GET ?action=portfolio_report[&officerId=][&period=week|&from=Y-m-d&to=Y-m-d]
    // Clerk Reports page (officerId = the clerk); admin may omit it for all.
    if ($action === 'portfolio_report') {
        $officerFilter = trim((string)($_GET['officerId'] ?? ''));
        $okDate = fn($d) => ($x = DateTimeImmutable::createFromFormat('!Y-m-d', $d)) && $x->format('Y-m-d') === $d;
        $todayD = new DateTimeImmutable($today);
        if ((string)($_GET['period'] ?? '') === 'week') {
            $monday = $todayD->modify('-' . ((int)$todayD->format('N') - 1) . ' days');
            $from = $monday->format('Y-m-d');
            $to = $monday->modify('+6 days')->format('Y-m-d');
        } else {
            $from = (string)($_GET['from'] ?? $todayD->format('Y-m-01'));
            $to = (string)($_GET['to'] ?? $todayD->format('Y-m-t'));
        }
        if (!$okDate($from) || !$okDate($to) || $from > $to) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Choose a valid From and To date.']);
            exit;
        }

        $buckets = [
            'current' => ['label' => 'Current (not yet due)', 'count' => 0, 'amount' => 0.0, 'balance' => 0.0],
            '1-30'    => ['label' => '1–30 days', 'count' => 0, 'amount' => 0.0, 'balance' => 0.0],
            '31-60'   => ['label' => '31–60 days', 'count' => 0, 'amount' => 0.0, 'balance' => 0.0],
            '61-90'   => ['label' => '61–90 days', 'count' => 0, 'amount' => 0.0, 'balance' => 0.0],
            '91-120'  => ['label' => '91–120 days', 'count' => 0, 'amount' => 0.0, 'balance' => 0.0],
            '120+'    => ['label' => 'Over 120 days', 'count' => 0, 'amount' => 0.0, 'balance' => 0.0],
            'settled' => ['label' => 'Fully paid', 'count' => 0, 'amount' => 0.0, 'balance' => 0.0],
        ];
        $agingRows = [];
        $mine = [];
        $kpi = ['accounts' => 0, 'outstanding' => 0.0, 'overdueAccounts' => 0, 'overdueAmount' => 0.0];

        // Six months back through the current month.
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = $todayD->modify('first day of this month')->modify("-$i months");
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'label' => $m->format('M Y'), 'due' => 0.0, 'collected' => 0.0];
        }

        // Workbook months among the six, keyed like the dues report's account
        // keys. They replace the schedule's due exactly as action=dues does,
        // so the chart never shows a month the cards would call empty.
        $snapDue = [];     // account key => [Y-m => actual due]
        $snapOrphan = [];  // Y-m => actual due for accounts no longer in the
                           // system (contract_id NULL) — action=dues sums
                           // those too, so the chart must not drop them.
        try {
            ihc_ensure_month_snapshots($pdo);
            $snapPh = implode(',', array_fill(0, count($months), '?'));
            $sres = $pdo->prepare("SELECT contract_id, legacy_code, officer_id, month, actual_due FROM legacy_month_snapshots WHERE month IN ($snapPh)");
            $sres->execute(array_keys($months));
            foreach ($sres->fetchAll() as $s) {
                if ($officerFilter !== '' && trim((string)$s['officer_id']) !== $officerFilter) continue;
                if ($s['contract_id'] === null || $s['contract_id'] === '') {
                    $snapOrphan[$s['month']] = ((float)($snapOrphan[$s['month']] ?? 0.0)) + (float)$s['actual_due'];
                    continue;
                }
                $skey = 'C:' . (int)$s['contract_id'];
                $snapDue[$skey][$s['month']] = ((float)($snapDue[$skey][$s['month']] ?? 0.0)) + (float)$s['actual_due'];
            }
            foreach ($snapOrphan as $ym => $amt) {
                if (isset($months[$ym])) $months[$ym]['due'] += (float)$amt;
            }
        } catch (Throwable $e) { /* history is optional */ }

        foreach ($contractRows as $c) {
            $oid = trim((string)($c['officer_id'] ?? ''));
            if ($officerFilter !== '' && $oid !== $officerFilter) continue;
            $cid = (int)$c['id'];
            $mine[$cid] = $c;
            $built = ihc_schedule($c, $paysByContract[$cid] ?? [], $today);
            $kpi['accounts']++;
            $kpi['outstanding'] += $built['outstanding'];

            $win = $dataWindow($c);
            $cut = $excelCut($c);
            $winMonth = $win ? substr($win['first'], 0, 7) : null;
            $schedDue = [];   // Y-m => scheduled amount (the raw ihc_schedule rows)

            $oldest = null; $overdueAmt = 0.0; $overdueCount = 0;
            foreach ($built['installments'] as $inst) {
                if ($inst['amount'] <= 0.009) continue;
                $ym = substr((string)$inst['dueDate'], 0, 7);
                if (isset($months[$ym])) $schedDue[$ym] = (($schedDue[$ym] ?? 0.0) + $inst['amount']);
                if (!$inst['paid'] && $inst['dueDate'] < $today) {
                    $overdueAmt += $inst['amount'] - $inst['paidAmount'];
                    $overdueCount++;
                    if ($oldest === null) $oldest = $inst['dueDate'];
                }
            }
            // Due per month, following the same data-window rules as the dues
            // report: live contracts keep their schedule; imported accounts
            // only count inside their workbook month (the Excel's own "Actual
            // due" there), older months only when a snapshot holds them, and
            // months after the workbook (December 2026 of a November import)
            // stay zero until the next workbook arrives.
            foreach ($months as $ym => $_) {
                if ($win === null) {
                    $months[$ym]['due'] += $schedDue[$ym] ?? 0.0;
                } elseif ($ym === $winMonth) {
                    $months[$ym]['due'] += $cut !== null ? (float)$cut['due'] : (float)($schedDue[$ym] ?? 0.0);
                } elseif ($ym < $winMonth) {
                    $months[$ym]['due'] += (float)($snapDue['C:' . $cid][$ym] ?? 0.0);
                }
                // $ym > $winMonth: no workbook yet — leave it at zero.
            }
            if (!empty($built['onHold'])) $key = 'current'; // needs monthly: nothing scheduled yet
            elseif ($built['settled']) $key = 'settled';
            elseif ($oldest === null) $key = 'current';
            else {
                $days = (int)((strtotime($today) - strtotime($oldest)) / 86400);
                $key = $days <= 30 ? '1-30' : ($days <= 60 ? '31-60' : ($days <= 90 ? '61-90' : ($days <= 120 ? '91-120' : '120+')));
                $kpi['overdueAccounts']++;
                $kpi['overdueAmount'] += $overdueAmt;
                $agingRows[] = [
                    'contractId' => $cid,
                    'accountCode' => 'CON-' . $cid,
                    'legacyCode' => $c['legacy_code'] ?? null,
                    'client' => (string)$c['client_name'],
                    'clerk' => (string)($c['clerk_name'] ?? '') ?: 'Unassigned',
                    'phone' => (string)$c['cellphone_number'],
                    'property' => (string)($c['property_address'] ?? ''),
                    'bucket' => $key,
                    'oldestDue' => $oldest,
                    'daysOverdue' => $days,
                    'installmentsOverdue' => $overdueCount,
                    'overdueAmount' => round($overdueAmt, 2),
                    'balance' => round($built['outstanding'], 2),
                ];
            }
            $buckets[$key]['count']++;
            $buckets[$key]['amount'] += $overdueAmt;
            $buckets[$key]['balance'] += $built['outstanding'];
        }
        usort($agingRows, fn($a, $b) => $b['daysOverdue'] <=> $a['daysOverdue']);

        // Cash actually received (raw payment amounts), per month and in range.
        $collections = [];
        $rangeTotal = 0.0;
        $byMethod = [];
        foreach ($pdo->query('SELECT id, contract_id, amount, payment_method, date_collected, or_number, remarks FROM payments ORDER BY date_collected DESC, id DESC') as $p) {
            if (!preg_match('/(\d+)\s*$/', (string)$p['contract_id'], $m)) continue;
            $cid = (int)$m[1];
            if (!isset($mine[$cid])) continue;
            $d = (string)$p['date_collected'];
            $amt = (float)$p['amount'];
            $ym = substr($d, 0, 7);
            if (isset($months[$ym])) $months[$ym]['collected'] += $amt;
            if ($d < $from || $d > $to) continue;
            $rangeTotal += $amt;
            $method = (string)$p['payment_method'];
            $byMethod[$method] = ($byMethod[$method] ?? 0) + $amt;
            $collections[] = [
                'paymentId' => (int)$p['id'],
                'date' => $d,
                'contractId' => $cid,
                'accountCode' => 'CON-' . $cid,
                'client' => (string)$mine[$cid]['client_name'],
                'amount' => round($amt, 2),
                'method' => $method,
                'orNumber' => (string)$p['or_number'],
                'remarks' => (string)($p['remarks'] ?? ''),
            ];
        }

        $monthList = array_values(array_map(function ($m) {
            $m['due'] = round($m['due'], 2);
            $m['collected'] = round($m['collected'], 2);
            $m['rate'] = $m['due'] > 0 ? round(min(100, $m['collected'] / $m['due'] * 100), 1) : null;
            return $m;
        }, $months));
        foreach ($buckets as &$b) { $b['amount'] = round($b['amount'], 2); $b['balance'] = round($b['balance'], 2); }
        unset($b);
        arsort($byMethod);

        echo json_encode([
            'success' => true,
            'today' => $today,
            'kpi' => [
                'accounts' => $kpi['accounts'],
                'outstanding' => round($kpi['outstanding'], 2),
                'overdueAccounts' => $kpi['overdueAccounts'],
                'overdueAmount' => round($kpi['overdueAmount'], 2),
                'collectedThisMonth' => round($months[$todayD->format('Y-m')]['collected'] ?? 0, 2),
            ],
            'aging' => ['buckets' => $buckets, 'rows' => $agingRows],
            'months' => $monthList,
            'collections' => [
                'from' => $from, 'to' => $to,
                'total' => round($rangeTotal, 2),
                'count' => count($collections),
                'byMethod' => array_map(fn($k, $v) => ['method' => $k, 'amount' => round($v, 2)], array_keys($byMethod), array_values($byMethod)),
                'rows' => $collections,
            ],
        ]);
        exit;
    }

    if ($action !== 'overview') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown action']);
        exit;
    }

    // ---- Overview: ledger rows, register, notifications, KPIs, cash flow ----
    $ledger = [];
    $register = [];
    $expected = 0.0;
    $dueSoonCount = 0;
    $emailToName = [];
    $idToName = [];

    foreach ($contractRows as $c) {
        $id = (int)$c['id'];
        $tcp = (float)$c['total_contract_price'];
        $discount = min($tcp, max(0.0, (float)($c['discount_amount'] ?? 0)));
        $netTcp = max(0.0, $tcp - $discount);
        $dp = (float)$c['downpayment'];
        $start = (string)$c['start_date'];

        // Same schedule + payment allocation the clerk and client dashboards
        // use: the ledger now describes the contract's real next payment, so
        // an admin and a clerk looking at one contract always see the same
        // type, amount, due date and status.
        $built = ihc_schedule($c, $paysByContract[$id] ?? [], $today);
        $next = $built['next'];
        $paid = $built['paid'];
        $outstanding = $built['outstanding'];
        $status = $next === null ? 'paid' : ihc_due_status($next['dueDate'], $today);
        if ($status === 'due-soon') $dueSoonCount++;

        $paymentType = $next === null
            ? 'Settled in Full'
            : ($next['kind'] === 'downpayment' ? 'Downpayment' : 'Installment Payment #' . $next['no']);
        $amountDue = $next === null ? 0.0 : $next['amount'];
        $dueDate = $next === null ? $start : $next['dueDate'];
        $clerk = $c['clerk_name'] !== null && $c['clerk_name'] !== '' ? (string)$c['clerk_name'] : 'Unassigned';
        $property = $c['property_address'] !== null && $c['property_address'] !== '' ? (string)$c['property_address'] : '—';
        $notif = $notifStatusOf($latestNotif[$id] ?? null);

        $ledger[] = [
            'id' => 'IHC-' . $id,
            'contractId' => $id,
            'client' => (string)$c['client_name'],
            'property' => $property,
            // Contact details so the admin can send the same payment reminder
            // the clerk sends — the Node route needs a recipient to deliver to.
            'email' => $c['email'] !== null ? (string)$c['email'] : '',
            'phone' => $c['cellphone_number'] !== null ? (string)$c['cellphone_number'] : '',
            'paymentType' => $paymentType,
            'amount' => $amountDue,
            'dueDate' => $dueDate,
            'status' => $status,
            'notification' => $notif,
            'clerk' => $clerk,
            'paid' => $paid,
            'tcp' => $tcp,
            'discount' => $discount,
            'netTcp' => $netTcp,
            // Whole-contract balance (the SOA "TOTAL DUE"), which is distinct
            // from 'amount' = what is due on the next installment.
            'outstanding' => $outstanding,
        ];
        $register[] = [
            'id' => 'IHC-' . $id,
            'contractId' => $id,
            'createdAt' => (string)($c['created_at'] ?? ''),
            'client' => (string)$c['client_name'],
            'property' => $property,
            'tcp' => $tcp,
            'discount' => $discount,
            'netTcp' => $netTcp,
            'downpayment' => $dp,
            'paid' => $paid,
            'outstanding' => $outstanding,
            'terms' => (int)$c['installment_terms'],
            'status' => $status,
            'clerk' => $clerk,
        ];

        $expected += $netTcp;
        $emailToName[strtolower((string)$c['email'])] = (string)$c['client_name'];
        $idToName[$id] = (string)$c['client_name'];
    }

    // Monthly collection totals across live contracts (this + previous month)
    $monthSumLive = function (string $month) use ($paidMonthByContract, $existing): float {
        $s = 0.0;
        foreach ($paidMonthByContract as $k => $months) {
            if (isset($existing[$k])) $s += $months[$month] ?? 0.0;
        }
        return $s;
    };
    $collectedMonth = round($monthSumLive(date('Y-m')), 2);
    $prevMonth = round($monthSumLive(date('Y-m', strtotime('-1 month'))), 2);
    $collectedTotal = round(array_sum($livePaid), 2);
    $efficiency = $expected > 0 ? round($collectedTotal / $expected * 100, 1) : 0;

    // Cash flow: last 6 months, actual = live payments per month
    $labels = [];
    $actual = [];
    $monthStart = strtotime(date('Y-m-01'));
    for ($i = 5; $i >= 0; $i--) {
        $m = date('Y-m', strtotime("-$i month", $monthStart));
        $labels[] = date('M', strtotime($m . '-01'));
        $actual[] = round($monthSumLive($m), 2);
    }

    // Notifications log view rows (newest first, capped)
    $notifications = [];
    foreach (array_reverse($notifRows) as $n) {
        if (count($notifications) >= 100) break;
        $cidDisplay = (string)$n['contract_id'];
        if (preg_match('/(\d+)\s*$/', $cidDisplay, $m) && isset($existing[(int)$m[1]])) {
            $cidDisplay = 'IHC-' . $m[1];
        }
        $email = strtolower((string)$n['client_email']);
        $channel = (string)$n['channel'];
        $recipient = (string)$n['client_email'];
        // SMS rows store the phone number in client_email (there is no phone
        // column), so resolve their client name through the contract id.
        $displayName = $emailToName[$email] ?? null;
        if ($displayName === null && preg_match('/(\d+)\s*$/', $cidDisplay, $mNum) && isset($idToName[(int)$mNum[1]])) {
            $displayName = $idToName[(int)$mNum[1]];
        }
        $notifications[] = [
            'time' => date('M j, H:i', strtotime((string)$n['sent_at'])),
            'client' => $displayName ?? $recipient,
            'contractId' => $cidDisplay,
            'channel' => $channel === 'ack_email' ? 'Acknowledgement' : ($channel === 'sms' ? 'SMS' : 'Email'),
            'recipient' => $recipient,
            'subject' => (string)$n['subject'],
            'status' => $n['status'] === '' ? 'pending' : (string)$n['status'],
        ];
    }

    // Holding / Reservation summary (§12) — best-effort if tables missing
    $holdingSummary = ['activeHolds'=>0,'expiringHolds'=>0,'reservedUnits'=>0,'pendingPayments'=>0];
    $expiringHoldsList = [];
    try {
        // Expire sweep (lazy)
        try {
            $expireMakesAvail = '1';
            try { $r=$pdo->query("SELECT rule_value FROM business_rules WHERE rule_key='holding_fee.expire_makes_available' LIMIT 1")->fetch(); if($r) $expireMakesAvail=(string)$r['rule_value']; } catch(Throwable $e){}
            $todayStr = date('Y-m-d');
            $sweepSt=$pdo->prepare("SELECT * FROM holding_fees WHERE status IN ('PENDING','PAID') AND expiration_date < ? AND converted_to_reservation_id IS NULL");
            $sweepSt->execute([$todayStr]);
            foreach($sweepSt->fetchAll() as $hf){
                $pdo->prepare("UPDATE holding_fees SET status='EXPIRED' WHERE id=?")->execute([$hf['id']]);
                if($expireMakesAvail==='1' && !empty($hf['property_unit_id'])){
                    $pdo->prepare("UPDATE property_units SET status='AVAILABLE', current_holding_fee_id=NULL WHERE id=? AND status='ON HOLD'")->execute([$hf['property_unit_id']]);
                }
            }
        } catch(Throwable $e){}

        $countSt = function(string $sql, array $params=[]) use ($pdo): int {
            if(!$params){ try { return (int)($pdo->query($sql)->fetch()['c'] ?? 0); } catch(Throwable $e){ return 0; } }
            try { $st=$pdo->prepare($sql); $st->execute($params); return (int)($st->fetch()['c'] ?? 0); } catch(Throwable $e){ return 0; }
        };
        $holdingSummary['activeHolds']     = $countSt("SELECT COUNT(*) c FROM holding_fees WHERE status='PAID' AND expiration_date >= ?", [$todayStr]);
        $holdingSummary['expiringHolds']   = $countSt("SELECT COUNT(*) c FROM holding_fees WHERE status='PAID' AND expiration_date BETWEEN ? AND DATE_ADD(?, INTERVAL 7 DAY)", [$todayStr, $todayStr]);
        $holdingSummary['reservedUnits']   = $countSt("SELECT COUNT(*) c FROM property_units WHERE status='RESERVED'");
        $holdingSummary['pendingPayments'] = $countSt("SELECT COUNT(*) c FROM holding_fees WHERE status='PENDING'");
        $holdingSummary['pendingPayments'] += $countSt("SELECT COUNT(*) c FROM reservation_fees WHERE status='PENDING'");

        // Expiring holds table sorted nearest first (§12). LEFT JOIN so
        // pre-contract holds (contract_id NULL) still surface with their client.
        $expSt=$pdo->prepare("SELECT hf.*, COALESCE(c.client_name, hf.client_name, p.full_name) AS client_name, COALESCE(pu.display_label, hf.property_address, c.property_address) AS unit_label FROM holding_fees hf LEFT JOIN contracts c ON c.id=hf.contract_id LEFT JOIN prospect_clients p ON p.id=hf.prospect_client_id LEFT JOIN property_units pu ON pu.id=hf.property_unit_id WHERE hf.status='PAID' AND hf.expiration_date >= ? ORDER BY hf.expiration_date ASC LIMIT 20");
        $expSt->execute([$todayStr]);
        foreach($expSt->fetchAll() as $r){
            $expiringHoldsList[] = ['client'=>$r['client_name'],'unit'=>$r['unit_label'],'amount'=>(float)$r['amount'],'expiration'=>$r['expiration_date'],'holdingFeeId'=>(int)$r['id'],'contractId'=>$r['contract_id']!==null?(int)$r['contract_id']:null];
        }
    } catch(Throwable $e){ /* tables missing -> keep defaults */ }

    echo json_encode([
        'success' => true,
        'today' => $today,
        'kpis' => [
            'expected' => round($expected, 2),
            'collectedMonth' => $collectedMonth,
            'collectedPrevMonth' => $prevMonth,
            'collectedTotal' => $collectedTotal,
            'efficiency' => $efficiency,
            'dueSoon' => $dueSoonCount,
        ],
        'holdingSummary' => $holdingSummary,
        'expiringHolds' => $expiringHoldsList,
        'cashFlow' => ['labels' => $labels, 'actual' => $actual],
        'rows' => $ledger,
        'contracts' => $register,
        'notifications' => $notifications,
    ]);
    exit;
} catch (Throwable $e) {
    ihc_api_error('ADMIN_REQUEST_FAILED', 'Unable to complete the request.', 500, $e, [
        'action' => $action ?? null,
    ]);
}
