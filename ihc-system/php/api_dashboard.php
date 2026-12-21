<?php
require_once __DIR__ . '/db-config.php';
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
$authUser = ihc_require_auth(['clerk']);

// IMPORTANT: this used to be `require_once '../db.php';`, but db.php is the
// New-Contract POST handler — it exits immediately with a 405 error for any
// non-POST request (like this GET request), so the dashboard could never
// load any data at all. Connect directly here instead of reusing that file.
try {
    $pdo = ihc_pdo();
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']);
    exit;
}

// officer_id is stored as VARCHAR (it can be alphanumeric, e.g. "DEMO-001"),
// so don't force-cast it to (int) — that silently turns any non-numeric ID
// into 0 and the query would never match a real officer.
$officerId = (string)$authUser['officerId'];

// Shared installment-schedule math — same file the admin and client endpoints
// use, so the three dashboards always agree on what is paid and what is due.
require_once __DIR__ . '/installment-schedule.php';
require_once __DIR__ . '/soa-builder.php';
soa_ensure_schema($pdo);

// contracts.account_class — the Active / Fully Paid / Cancelled / For Review
// badge on the clerk's client list. Self-heal only; this endpoint never writes
// an account status.
require_once __DIR__ . '/legacy-import.php';
try { ihc_ensure_account_class($pdo); } catch (Throwable $e) { /* keep serving */ }

if ($officerId === '') {
    echo json_encode(['success' => false, 'message' => 'Invalid Officer ID']);
    exit;
}

// Account revocation: deleting a clerk from the admin console removes their
// officers row, so an old browser session must not keep reading the ledger.
$officerStmt = $pdo->prepare('SELECT role FROM officers WHERE id = ? LIMIT 1');
$officerStmt->execute([$officerId]);
$officerRow = $officerStmt->fetch();
if (!$officerRow || strtolower(trim((string)$officerRow['role'])) !== 'clerk') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This clerk account is no longer active. Please contact the administrator.']);
    exit;
}

$stmt = $pdo->prepare('SELECT c.* FROM contracts c WHERE c.officer_id = ? ORDER BY c.id');
$stmt->execute([$officerId]);
$clients = $stmt->fetchAll(PDO::FETCH_ASSOC); // FETCH_ASSOC keeps the array clean

if (($_GET['action'] ?? '') === 'notifications') {
    $contractCodes = [];
    $clientNames = [];
    foreach ($clients as $client) {
        $contractId = (string)(int)$client['id'];
        $contractCodes[] = 'CON-' . $contractId;
        $contractCodes[] = $contractId;
        $contractCodes[] = 'IHC-' . $contractId;
        $clientNames[(int)$contractId] = (string)$client['client_name'];
    }

    $notifications = [];
    if ($contractCodes) {
        $placeholders = implode(',', array_fill(0, count($contractCodes), '?'));
        $notificationStmt = $pdo->prepare(
            "SELECT contract_id, client_email, channel, subject, status, sent_at
             FROM notifications_logs
             WHERE contract_id IN ($placeholders)
               AND reminder_type IN ('manual', 'payment_posted')
             ORDER BY sent_at DESC, id DESC
             LIMIT 200"
        );
        $notificationStmt->execute($contractCodes);
        foreach ($notificationStmt->fetchAll(PDO::FETCH_ASSOC) as $notification) {
            if (!preg_match('/(\d+)\s*$/', (string)$notification['contract_id'], $match)) continue;
            $contractId = (int)$match[1];
            if (!isset($clientNames[$contractId])) continue;
            $notifications[] = [
                'sentAt' => (string)$notification['sent_at'],
                'client' => $clientNames[$contractId],
                'contractId' => 'CON-' . $contractId,
                'channel' => (string)$notification['channel'],
                'recipient' => (string)$notification['client_email'],
                'subject' => (string)$notification['subject'],
                'status' => (string)$notification['status'],
            ];
        }
    }

    echo json_encode(['success' => true, 'notifications' => $notifications]);
    exit;
}

// payments.contract_id stores prefixed codes ('CON-19', sometimes a bare '7'
// or 'IHC-14'), so query those variants for this clerk's contracts and fold
// the rows onto integer ids in PHP. Never JOIN payments to contracts here:
// their mixed collations can fail at runtime (see AGENTS.md).
$paymentContractCodes = [];
foreach ($clients as $client) {
    $contractId = (string)(int)$client['id'];
    $paymentContractCodes[] = 'CON-' . $contractId;
    $paymentContractCodes[] = $contractId;
    $paymentContractCodes[] = 'IHC-' . $contractId;
}

$payments = [];
if ($paymentContractCodes) {
    $placeholders = implode(',', array_fill(0, count($paymentContractCodes), '?'));
    $paymentsStmt = $pdo->prepare(
        'SELECT id, contract_id, amount, date_collected, or_number, payment_method, installment_kind, installment_no
         FROM payments
         WHERE contract_id IN (' . $placeholders . ')
         ORDER BY date_collected, id'
    );
    $paymentsStmt->execute($paymentContractCodes);
    $payments = $paymentsStmt->fetchAll(PDO::FETCH_ASSOC);
}

$principalByPayment = [];
$allocationTargetByPayment = [];
try {
    if ($payments) {
        $paymentIds = array_map(static function (array $payment): int {
            return (int)$payment['id'];
        }, $payments);
        $placeholders = implode(',', array_fill(0, count($paymentIds), '?'));
        $principalStmt = $pdo->prepare(
            'SELECT payment_id, SUM(principal_amount) AS principal_amount
             FROM payment_allocations
             WHERE payment_id IN (' . $placeholders . ')
             GROUP BY payment_id'
        );
        $principalStmt->execute($paymentIds);
        foreach ($principalStmt as $allocation) {
            $principalByPayment[(int)$allocation['payment_id']] = (float)$allocation['principal_amount'];
        }

        $allocationTargetsStmt = $pdo->prepare(
            'SELECT payment_id, installment_kind, installment_no
             FROM payment_allocations
             WHERE payment_id IN (' . $placeholders . ')
             ORDER BY id'
        );
        $allocationTargetsStmt->execute($paymentIds);
        foreach ($allocationTargetsStmt as $allocation) {
            $paymentId = (int)$allocation['payment_id'];
            if (!isset($allocationTargetByPayment[$paymentId])) {
                $allocationTargetByPayment[$paymentId] = [
                    'kind' => (string)$allocation['installment_kind'],
                    'no' => $allocation['installment_no'],
                ];
            }
        }
    }
} catch (Throwable $e) {
    $principalByPayment = [];
    $allocationTargetByPayment = [];
}
$paidByContract = [];   // contract id => chronological payment rows
$latestPaymentByContract = [];
foreach ($payments as $p) {
    if (!preg_match('/(\d+)\s*$/', (string)$p['contract_id'], $m)) continue;
    $contractKey = (int)$m[1];
    $paidByContract[$contractKey][] = [
        'amount'         => (float)$p['amount'],
        'principalAmount'=> $principalByPayment[(int)$p['id']] ?? null,
        'date'           => (string)$p['date_collected'],
        'orNumber'       => $p['or_number'] !== null ? (string)$p['or_number'] : null,
        'method'         => $p['payment_method'] !== null ? (string)$p['payment_method'] : null,
    ];
    $paymentId = (int)$p['id'];
    if (!isset($latestPaymentByContract[$contractKey]) || $paymentId > $latestPaymentByContract[$contractKey]['id']) {
        $allocationTarget = $allocationTargetByPayment[$paymentId] ?? [];
        $latestKind = strtolower(trim((string)($p['installment_kind'] ?? ($allocationTarget['kind'] ?? ''))));
        $latestNo = $p['installment_no'] ?? ($allocationTarget['no'] ?? null);
        $latestType = $latestKind === 'downpayment'
            ? 'Downpayment'
            : ($latestKind !== '' && $latestNo !== null ? 'Installment Payment #' . (int)$latestNo : ($latestKind !== '' ? 'Installment Payment' : 'Scheduled Payment'));
        $latestPaymentByContract[$contractKey] = [
            'id' => $paymentId,
            'kind' => $latestKind,
            'no' => $latestNo !== null && $latestNo !== '' ? (int)$latestNo : null,
            'type' => $latestType,
        ];
    }
}

// Collections belong to the clerk who posted the payment, not merely to a
// contract that happens to be assigned to them. This makes the KPI persist
// across page reloads and reflect every successful Post to Ledger action.
$collectionsStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(amount), 0) AS total_collections FROM payments WHERE posted_by = ?'
);
$collectionsStmt->execute([$officerId]);
$totalCollections = (float)($collectionsStmt->fetch()['total_collections'] ?? 0);

// Map the database columns to the keys expected by the frontend, advancing
// each contract to its real next due: the downpayment is cleared first, then
// the monthly installments take over as the next payment.
$formattedClients = [];
foreach ($clients as $c) {
    $cid = (int)$c['id'];
    $terms = max(1, (int)($c['installment_terms'] ?? 1));
    $accountClass = strtoupper(trim((string)($c['account_class'] ?? '')));

    $schedule = ihc_schedule($c, $paidByContract[$cid] ?? []);
    $next = $schedule['next'];
    $paidTerms = count(array_filter(
        $schedule['installments'],
        static function (array $installment): bool {
            return ($installment['kind'] ?? '') === 'installment' && !empty($installment['paid']);
        }
    ));
    $discount = isset($c['discount_amount']) ? (float)$c['discount_amount'] : 0.0;
    $netPrice = isset($c['total_contract_price'])
        ? max(0.0, (float)$c['total_contract_price'] - $discount)
        : null;
    $outstanding = $netPrice !== null
        ? max(0.0, round($netPrice - (float)$schedule['paid'], 2))
        : null;

    $formattedClients[] = [
        'accountCode'     => 'CON-' . $c['id'],          // Using the primary key 'id'
        'legacyCode'      => (string)($c['legacy_code'] ?? ''), // Excel/legacy code, for search
        'contractId'      => (int)$c['id'],
        'createdAt'       => (string)($c['created_at'] ?? ''),
        'name'            => $c['client_name'],          // Matches your DB
        'email'           => $c['email'],                // Matches your DB
        'phone'           => $c['cellphone_number'],     // matches your DB
        'propertyAddress' => $c['property_address'] ?? null,
        'accountClass'    => $accountClass,
        'totalPrice'      => isset($c['total_contract_price']) ? (float)$c['total_contract_price'] : null,
        'terms'           => $terms,
        'paidTerms'       => $paidTerms,
        'amountPaid'      => $schedule['paid'],
        'outstandingBalance' => $outstanding,
        'nextDueDate'     => $next ? $next['dueDate'] : (string)$c['start_date'],
        'nextAmount'      => $next ? $next['amount'] : 0,
        'nextStatus'      => $next ? 'Pending Payment' : (!empty($schedule['onHold']) ? 'Needs Monthly' : 'Paid'),
        'nextType'        => $next ? $next['kind'] : (!empty($schedule['onHold']) ? 'needs_monthly' : 'settled'),
        'nextInstallmentNo' => $next ? $next['no'] : null,
        'latestPaymentId' => $latestPaymentByContract[$cid]['id'] ?? null,
        'latestPaymentKind' => $latestPaymentByContract[$cid]['kind'] ?? null,
        'latestPaymentNo' => $latestPaymentByContract[$cid]['no'] ?? null,
        'latestPaymentType' => $latestPaymentByContract[$cid]['type'] ?? null,
    ];
}

echo json_encode([
    'success' => true,
    'clients' => $formattedClients,
    'totalCollections' => $totalCollections
]);
