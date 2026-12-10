<?php
declare(strict_types=1);
require_once __DIR__ . '/db-config.php';
require_once __DIR__ . '/installment-schedule.php';
require_once __DIR__ . '/legacy-import.php';

/**
 * Account status from the Excel / CSV REMARKS column.
 *
 * A clerk or admin uploads a workbook; for each row the REMARKS cell decides where the
 * account belongs:
 *   ONGOING   → Active Accounts
 *   FINISHED  → Fully Paid Accounts (REMARKS word: FULLY PAID)
 *   CANCELLED → Cancelled Accounts
 *   anything else / blank → flagged for manual review (REVIEW)
 * Only these exact words count. Payment completion never classifies an
 * account. Rows are matched to the clerk's EXISTING accounts (Excel code, then
 * buyer name + property, then a unique buyer name), so re-uploading an updated
 * file updates those accounts and never creates new ones or duplicates.
 * Balances, schedules and payment history are never changed, and there is no
 * delete action.
 *
 * POST JSON {action, officerId, ...}
 *   preview  {headers:[...], rows:[{n, cells:[...]}], fileName}
 *   commit   same + confirm:true   (re-runs the analysis; never trusts the preview)
 *   list     {status: ONGOING|FINISHED|CANCELLED|REVIEW}  (REVIEW includes never-classified)
 *   counts   → accounts per status for this officer (admin: every account)
 *   set      {contractId, status: ONGOING|FINISHED|CANCELLED, note}  (manual review decision)
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Only POST requests are allowed.']);
    exit;
}

const AS_MAX_ROWS = 5000;
const AS_CLASSES = ['ONGOING', 'FINISHED', 'CANCELLED'];

function as_fail(string $message, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

function as_norm_header($h): string {
    $h = preg_replace('/^\x{FEFF}/u', '', (string)$h);
    return strtoupper(trim(preg_replace('/\s+/', ' ', $h)));
}

function as_str($v): string {
    if ($v === null) return '';
    if (is_float($v) && floor($v) == $v && abs($v) < 1e15) return (string)(int)$v;
    return trim(preg_replace('/\s+/', ' ', (string)$v));
}

function as_key(string ...$parts): string {
    return strtolower(preg_replace('/[^a-z0-9]/i', '', implode('|', $parts)));
}

/** Same label the import builds: "Block 7 Lot 5, Phase 1, The Mandara". */
function as_property(string $blk, string $lot, string $phase, string $project): string {
    $blockLot = trim(($blk !== '' ? 'Block ' . $blk : '') . ($lot !== '' ? ' Lot ' . $lot : ''));
    $phaseText = $phase === '' ? '' : (preg_match('/^\d+[A-Z]?$/i', $phase) ? 'Phase ' . strtoupper($phase) : $phase);
    return mb_substr(implode(', ', array_filter([$blockLot, $phaseText, $project], fn($s) => $s !== '')), 0, 500);
}

function as_officer(PDO $pdo, string $officerId): array {
    if ($officerId === '') as_fail('officerId is required.');
    $st = $pdo->prepare('SELECT id, full_name, role, officer_code FROM officers WHERE id = ? LIMIT 1');
    $st->execute([$officerId]);
    $o = $st->fetch();
    if (!$o) as_fail('Your officer account was not found.', 403);
    $role = strtolower(trim((string)$o['role']));
    if (!in_array($role, ['clerk', 'admin'], true)) as_fail('Only clerk and admin accounts can manage account status.', 403);
    return $o;
}

/** Admin manages every account; a clerk only their own. */
function as_is_admin(array $officer): bool {
    return strtolower(trim((string)$officer['role'])) === 'admin';
}

function as_audit(PDO $pdo, string $action, ?int $contractId, ?string $from, ?string $to, array $officer, array $details): void {
    try {
        $pdo->prepare(
            'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([$action, $contractId, $from, $to, (string)$officer['id'], (string)$officer['full_name'], json_encode($details)]);
    } catch (Throwable $e) { /* audit is best-effort */ }
}

/**
 * Read the upload and decide each row. Returns rows + summary; touches nothing.
 */
function as_analyze(PDO $pdo, array $officer, array $headers, array $rows): array {
    if (!$headers) as_fail('The file has no header row.');
    if (count($rows) > AS_MAX_ROWS) as_fail('The file has more than ' . AS_MAX_ROWS . ' rows. Split it and upload again.');

    $H = array_map('as_norm_header', $headers);
    $find = function (array $names) use ($H): ?int {
        foreach ($names as $n) foreach ($H as $i => $h) if ($h === $n) return $i;
        return null;
    };
    $code = strtoupper(trim((string)($officer['officer_code'] ?? '')));

    $col = [
        'remarks' => (function () use ($H, $rows) {
            // Workbooks can have several "Remarks" columns (e.g. a notes column after Status
            // and the status REMARKS column at the far right). Use the one holding the
            // ONGOING / FULLY PAID / CANCELLED words; if none does, the right-most one.
            $cands = [];
            foreach ($H as $i => $h) if ($h === 'REMARKS' || $h === 'REMARK') $cands[] = $i;
            if (!$cands) return null;
            $best = end($cands); $bestScore = 0;
            foreach ($cands as $i) {
                $score = 0;
                foreach ($rows as $r) {
                    $cells = is_array($r['cells'] ?? null) ? $r['cells'] : [];
                    if (ihc_class_from_remarks(as_str($cells[$i] ?? '')) !== null) $score++;
                }
                if ($score > $bestScore || ($score === $bestScore && $score > 0 && $i > $best)) { $best = $i; $bestScore = $score; }
            }
            return $best;
        })(),
        'code'  => $find(array_values(array_filter([$code !== '' ? $code . ' CODE' : null, 'AJ CODE', 'CODE', 'ACCOUNT CODE', 'LEGACY CODE', 'EXCEL CODE']))),
        'account' => $find(['ACCOUNT NO', 'ACCOUNT NO.', 'ACCOUNT NUMBER', 'CONTRACT ID', 'CONTRACT NO', 'CONTRACT NO.']),
        'name'    => (function () use ($H) {
            foreach ($H as $i => $h) if (strpos($h, 'BUYER') === 0 && strpos($h, 'NAME') !== false) return $i;
            foreach ($H as $i => $h) if (in_array($h, ['CLIENT NAME', 'CLIENT', 'NAME', 'BUYER'], true)) return $i;
            return null;
        })(),
        'property'=> $find(['PROPERTY', 'PROPERTY ADDRESS', 'UNIT']),
        'project' => $find(['PROJECT']),
        'phase'   => $find(['PHASE']),
        'blk'     => $find(['BLK', 'BLOCK']),
        'lot'     => $find(['LOT']),
        'officer' => $find(['COLLECTION OFFICER']),
    ];
    if ($col['remarks'] === null) as_fail('Could not find a "REMARKS" column in this file.');
    if ($col['code'] === null && $col['account'] === null && $col['name'] === null) {
        as_fail('The file needs a column that identifies the account: an Excel code (e.g. "AJ CODE"), "ACCOUNT NO" (CON-…), or the buyer\'s name.');
    }

    // A clerk's own accounts only; an admin can match any account in the system.
    $sql = 'SELECT id, client_name, property_address, legacy_code, account_class FROM contracts' .
        (as_is_admin($officer) ? '' : ' WHERE officer_id = ?');
    $st = $pdo->prepare($sql);
    $st->execute(as_is_admin($officer) ? [] : [(string)$officer['id']]);
    $mine = [];
    $byCode = []; $byKey = []; $byName = [];
    foreach ($st->fetchAll() as $c) {
        $id = (int)$c['id'];
        $mine[$id] = $c;
        $lc = strtoupper(trim((string)$c['legacy_code']));
        if ($lc !== '') $byCode[$lc][] = $id;
        $byKey[as_key((string)$c['client_name'], (string)$c['property_address'])][] = $id;
        $byName[as_key((string)$c['client_name'])][] = $id;
    }

    $cell = fn(array $cells, ?int $i) => $i === null ? null : ($cells[$i] ?? null);
    $out = [];
    $otherOfficer = 0;
    $seen = []; // contract id => row index in $out

    foreach ($rows as $r) {
        $n = (int)($r['n'] ?? 0);
        $cells = is_array($r['cells'] ?? null) ? $r['cells'] : [];

        $rowOfficer = strtoupper(as_str($cell($cells, $col['officer'])));
        if ($rowOfficer !== '' && $code !== '' && $rowOfficer !== $code) { $otherOfficer++; continue; }

        $name = as_str($cell($cells, $col['name']));
        $legacy = strtoupper(as_str($cell($cells, $col['code'])));
        $acct = as_str($cell($cells, $col['account']));
        $property = as_str($cell($cells, $col['property']));
        if ($property === '' && ($col['project'] !== null || $col['blk'] !== null)) {
            $property = as_property(as_str($cell($cells, $col['blk'])), as_str($cell($cells, $col['lot'])),
                                    as_str($cell($cells, $col['phase'])), as_str($cell($cells, $col['project'])));
        }
        $remarks = as_str($cell($cells, $col['remarks']));
        if ($name === '' && $legacy === '' && $acct === '' && $remarks === '') continue; // blank/total line

        // Match: account no → Excel code → name + property → unique name.
        $cid = null; $matchedBy = null; $ambiguous = false;
        if ($acct !== '' && preg_match('/(\d+)\s*$/', $acct, $m) && isset($mine[(int)$m[1]])) { $cid = (int)$m[1]; $matchedBy = 'account no.'; }
        if ($cid === null && $legacy !== '' && isset($byCode[$legacy])) {
            if (count($byCode[$legacy]) === 1) { $cid = $byCode[$legacy][0]; $matchedBy = 'Excel code'; } else $ambiguous = true;
        }
        if ($cid === null && $name !== '' && $property !== '' && isset($byKey[as_key($name, $property)])) {
            $ids = $byKey[as_key($name, $property)];
            if (count($ids) === 1) { $cid = $ids[0]; $matchedBy = 'name + property'; } else $ambiguous = true;
        }
        if ($cid === null && $name !== '' && isset($byName[as_key($name)])) {
            $ids = $byName[as_key($name)];
            if (count($ids) === 1) { $cid = $ids[0]; $matchedBy = 'name'; } else $ambiguous = true;
        }

        $detected = ihc_class_from_remarks($remarks);
        $reason = null;
        if ($detected === null) {
            $reason = $remarks === '' ? 'REMARKS is blank' : 'REMARKS "' . mb_substr($remarks, 0, 60) . '" is not ONGOING, FULLY PAID or CANCELLED';
        }
        $newClass = $detected ?? 'REVIEW';

        $row = [
            'n' => $n,
            'name' => $name !== '' ? $name : ($cid ? (string)$mine[$cid]['client_name'] : ''),
            'property' => $property !== '' ? $property : ($cid ? (string)$mine[$cid]['property_address'] : ''),
            'legacyCode' => $legacy !== '' ? $legacy : null,
            'remarks' => $remarks,
            'detected' => $newClass,
            'reason' => $reason,
            'contractId' => $cid,
            'accountCode' => $cid ? 'CON-' . $cid : null,
            'matchedBy' => $matchedBy,
            'current' => $cid ? ($mine[$cid]['account_class'] ?: null) : null,
            'action' => 'skip',
            'note' => null,
        ];

        if ($cid === null) {
            $row['note'] = $ambiguous
                ? 'More than one of your accounts matches this row. Set its status by hand from For Review.'
                : 'Not found among your accounts. Import it first (Import Accounts), then upload again.';
        } elseif (isset($seen[$cid])) {
            // Same account listed twice: agree → keep one; disagree → manual review.
            $prev = &$out[$seen[$cid]];
            if ($prev['detected'] !== $newClass) {
                $prev['detected'] = 'REVIEW';
                $prev['reason'] = 'Listed more than once with different remarks (rows ' . $prev['n'] . ' and ' . $n . ')';
                $prev['action'] = ($prev['current'] === 'REVIEW') ? 'unchanged' : 'update';
            }
            unset($prev);
            $row['note'] = 'Duplicate of row ' . $out[$seen[$cid]]['n'] . ' (same account) — counted once.';
            $row['contractId'] = null; // never applied twice
        } else {
            $row['action'] = ($row['current'] === $newClass) ? 'unchanged' : 'update';
            $seen[$cid] = count($out);
        }
        $out[] = $row;
    }

    $sum = ['ONGOING' => 0, 'FINISHED' => 0, 'CANCELLED' => 0, 'REVIEW' => 0, 'notFound' => 0, 'duplicates' => 0, 'updates' => 0, 'unchanged' => 0, 'otherOfficer' => $otherOfficer, 'rows' => count($out)];
    foreach ($out as $r) {
        if ($r['contractId'] === null) { if (strpos((string)$r['note'], 'Duplicate') === 0) $sum['duplicates']++; else $sum['notFound']++; continue; }
        $sum[$r['detected']]++;
        if ($r['action'] === 'update') $sum['updates']++; else $sum['unchanged']++;
    }
    return ['rows' => $out, 'summary' => $sum, 'columns' => array_map(fn($i) => $i === null ? null : (string)$headers[$i], $col)];
}

/** Balance per contract from the shared schedule (same math as the dashboards). */
function as_balances(PDO $pdo, array $contracts): array {
    if (!$contracts) return [];
    $ids = array_map(fn($c) => (int)$c['id'], $contracts);
    $want = array_flip($ids);
    $principal = [];
    try {
        foreach ($pdo->query('SELECT payment_id, SUM(principal_amount) p FROM payment_allocations GROUP BY payment_id') as $a) $principal[(int)$a['payment_id']] = (float)$a['p'];
    } catch (Throwable $e) { $principal = []; }
    $pays = []; $last = []; $cash = [];
    foreach ($pdo->query('SELECT id, contract_id, amount, date_collected FROM payments ORDER BY date_collected, id') as $p) {
        if (!preg_match('/(\d+)\s*$/', (string)$p['contract_id'], $m)) continue;
        $k = (int)$m[1];
        if (!isset($want[$k])) continue;
        $amt = (float)$p['amount'];
        $pa = $principal[(int)$p['id']] ?? $amt;
        $pays[$k][] = ['date' => (string)$p['date_collected'], 'amount' => $pa, 'principalAmount' => $pa, 'cash' => $amt];
        $cash[$k] = ($cash[$k] ?? 0.0) + $amt;
        $last[$k] = (string)$p['date_collected'];
    }
    $out = [];
    foreach ($contracts as $c) {
        $id = (int)$c['id'];
        $s = ihc_schedule($c, $pays[$id] ?? []);
        $total = (float)($c['total_contract_price'] ?? 0);
        $out[$id] = [
            'balance' => round(max(0.0, $total - (float)$s['paid']), 2),
            'collected' => round($cash[$id] ?? 0.0, 2),
            'payments' => count($pays[$id] ?? []),
            'lastPayment' => $last[$id] ?? null,
        ];
    }
    return $out;
}

try {
    $pdo = ihc_pdo();
    ihc_ensure_legacy_contract_columns($pdo);
    ihc_ensure_account_class($pdo);

    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 40 * 1024 * 1024) as_fail('The upload is too large.');
    $data = json_decode($raw, true);
    if (!is_array($data)) as_fail('Invalid JSON request.');

    $action = (string)($data['action'] ?? '');
    $officer = as_officer($pdo, trim((string)($data['officerId'] ?? '')));
    $officerId = (string)$officer['id'];

    if ($action === 'counts') {
        $admin = as_is_admin($officer);
        $st = $pdo->prepare('SELECT COALESCE(NULLIF(account_class, \'\'), \'REVIEW\') cls, COUNT(*) n FROM contracts' .
            ($admin ? '' : ' WHERE officer_id = ?') . ' GROUP BY cls');
        $st->execute($admin ? [] : [$officerId]);
        $counts = ['ONGOING' => 0, 'FINISHED' => 0, 'CANCELLED' => 0, 'REVIEW' => 0];
        foreach ($st->fetchAll() as $r) {
            $k = in_array($r['cls'], AS_CLASSES, true) ? $r['cls'] : 'REVIEW';
            $counts[$k] += (int)$r['n'];
        }
        echo json_encode(['success' => true, 'counts' => $counts]);
        exit;
    }

    if ($action === 'list') {
        $status = strtoupper(trim((string)($data['status'] ?? '')));
        if (!in_array($status, ['ONGOING', 'FINISHED', 'CANCELLED', 'REVIEW'], true)) as_fail('Unknown status.');
        $where = []; $params = [];
        if (!as_is_admin($officer)) { $where[] = 'officer_id = ?'; $params[] = $officerId; }
        if ($status === 'REVIEW') {
            $where[] = "(account_class IS NULL OR account_class NOT IN ('ONGOING','FINISHED','CANCELLED'))";
        } else {
            $where[] = 'account_class = ?';
            $params[] = $status;
        }
        $st = $pdo->prepare('SELECT * FROM contracts WHERE ' . implode(' AND ', $where) . ' ORDER BY client_name, id');
        $st->execute($params);
        $rows = $st->fetchAll();
        $bal = as_balances($pdo, $rows);
        $accounts = array_map(function ($c) use ($bal) {
            $id = (int)$c['id'];
            return [
                'contractId' => $id,
                'accountCode' => 'CON-' . $id,
                'legacyCode' => $c['legacy_code'] ?: null,
                'client' => (string)$c['client_name'],
                'property' => (string)($c['property_address'] ?? ''),
                'class' => $c['account_class'] ?: null,
                'remarks' => $c['account_class_remarks'],
                'excelStatus' => $c['account_status'] ?? null,
                'source' => $c['account_class_source'],
                'classifiedAt' => $c['account_class_at'],
                'classifiedBy' => $c['account_class_by'],
                'totalPrice' => (float)($c['total_contract_price'] ?? 0),
            ] + ($bal[$id] ?? ['balance' => 0.0, 'collected' => 0.0, 'payments' => 0, 'lastPayment' => null]);
        }, $rows);
        echo json_encode(['success' => true, 'status' => $status, 'accounts' => $accounts]);
        exit;
    }

    if ($action === 'set') {
        $cid = (int)($data['contractId'] ?? 0);
        $status = strtoupper(trim((string)($data['status'] ?? '')));
        $note = mb_substr(trim((string)($data['note'] ?? '')), 0, 200);
        if (!in_array($status, AS_CLASSES, true)) as_fail('Choose ONGOING, FULLY PAID or CANCELLED.');
        $admin = as_is_admin($officer);
        $st = $pdo->prepare('SELECT id, account_class FROM contracts WHERE id = ?' . ($admin ? '' : ' AND officer_id = ?'));
        $st->execute($admin ? [$cid] : [$cid, $officerId]);
        $c = $st->fetch();
        if (!$c) as_fail($admin ? 'That account was not found.' : 'That account is not one of yours.', 403);
        $pdo->prepare("UPDATE contracts SET account_class = ?, account_class_remarks = ?, account_class_source = 'manual',
                       account_class_at = NOW(), account_class_by = ? WHERE id = ?")
            ->execute([$status, $note !== '' ? $note : 'Set by hand (manual review)', (string)$officer['full_name'], $cid]);
        as_audit($pdo, 'account.status_set', $cid, $c['account_class'] ?: null, $status, $officer, ['note' => $note]);
        echo json_encode(['success' => true, 'contractId' => $cid, 'status' => $status]);
        exit;
    }

    if ($action === 'preview' || $action === 'commit') {
        $headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];
        $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
        $result = as_analyze($pdo, $officer, $headers, $rows);

        if ($action === 'preview') {
            echo json_encode(['success' => true] + $result);
            exit;
        }

        if (($data['confirm'] ?? false) !== true) as_fail('Review the preview and confirm before updating.');
        $fileName = mb_substr(trim((string)($data['fileName'] ?? '')), 0, 120);
        $admin = as_is_admin($officer);
        $applied = 0;
        $pdo->beginTransaction();
        try {
            $up = $pdo->prepare("UPDATE contracts SET account_class = ?, account_class_remarks = ?, account_class_source = 'upload',
                                 account_class_at = NOW(), account_class_by = ? WHERE id = ?" . ($admin ? '' : ' AND officer_id = ?'));
            foreach ($result['rows'] as $r) {
                if ($r['contractId'] === null || $r['action'] !== 'update') continue;
                $remark = $r['detected'] === 'REVIEW' ? ($r['reason'] ?? 'Needs review') : $r['remarks'];
                $args = [$r['detected'], mb_substr((string)$remark, 0, 255), (string)$officer['full_name'], $r['contractId']];
                if (!$admin) $args[] = $officerId;
                $up->execute($args);
                $applied += $up->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        as_audit($pdo, 'account.status_upload', null, null, null, $officer, ['file' => $fileName, 'summary' => $result['summary'], 'applied' => $applied]);
        echo json_encode(['success' => true, 'applied' => $applied, 'summary' => $result['summary']]);
        exit;
    }

    as_fail('Unknown action.');
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
}
