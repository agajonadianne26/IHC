<?php
declare(strict_types=1);
require_once __DIR__ . '/db-config.php';
require_once __DIR__ . '/installment-schedule.php';
require_once __DIR__ . '/legacy-import.php';

/**
 * Collection-Excel import — migrates a clerk's existing (ongoing) accounts
 * from the collection officer workbook into `contracts`.
 *
 * The Excel has no TCP / downpayment / terms, so each account is imported as
 * an OPENING BALANCE at the workbook's cutoff month (the last
 * "AR Balance as of <Month> <Year>" column):
 *   total_contract_price = opening_balance = AR balance, downpayment = 0,
 *   monthly_amortization = that month's actual due (fallback: month column),
 *   installment_terms    = ceil(balance / monthly),
 *   first due            = cutoff due date minus the months in ARREARS
 *                          (or the month after Last Due Date Paid for
 *                          ADVANCE accounts),
 *   start_date           = first due minus one month (ihc_schedule() puts
 *                          installment #1 at start_date + 1 month).
 * Collections already recorded for the cutoff month are imported as payments.
 * Every original cell is kept in contracts.legacy_data (JSON).
 *
 * The browser parses the workbook (SheetJS) and posts {headers, rows}; ALL
 * mapping and validation happens here, and `commit` re-runs it rather than
 * trusting the preview. Rows are assigned to the uploading clerk and must
 * carry that clerk's officer_code in "Collection Officer".
 *
 * POST JSON {action, officerId, ...}
 *   preview          {headers:[...], rows:[{n, cells:[...]}]}
 *   commit           same + overrides:{ "<n>": {include, email, phone, allowDuplicate, name, property, balance, monthly, firstDue} }
 *   incomplete       → this clerk's imported accounts still missing contact info
 *   complete_contact {contractId, email, phone}
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Only POST requests are allowed.']);
    exit;
}

const IMP_MONTHS = ['JAN'=>1,'FEB'=>2,'MAR'=>3,'APR'=>4,'MAY'=>5,'JUN'=>6,'JUL'=>7,'AUG'=>8,'SEP'=>9,'OCT'=>10,'NOV'=>11,'DEC'=>12];
const IMP_MAX_ROWS = 3000;

function imp_fail(string $message, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

function imp_norm_header($h): string {
    $h = preg_replace('/^\x{FEFF}/u', '', (string)$h); // CSV byte-order mark
    return strtoupper(trim(preg_replace('/\s+/', ' ', $h)));
}

function imp_str($v): string {
    if ($v === null) return '';
    if (is_float($v) && floor($v) == $v && abs($v) < 1e15) return (string)(int)$v;
    return trim(preg_replace('/\s+/', ' ', (string)$v));
}

function imp_num($v): ?float {
    if ($v === null) return null;
    if (is_int($v) || is_float($v)) return (float)$v;
    // Tolerate stray characters typed into amount cells ("273,608.19  \", "₱ 5,000").
    $s = preg_replace('/[^0-9.\-]/', '', (string)$v);
    if ($s === '' || !is_numeric($s)) return null;
    return (float)$s;
}

function imp_date($v): ?string {
    $s = imp_str($v);
    if ($s === '') return null;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $m)) {
        [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/', $s, $m)) {
        [$mo, $d, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if ($y < 100) $y += 2000;
    } else {
        return null;
    }
    if ($y < 1990 || $y > 2100 || !checkdate($mo, $d, $y)) return null;
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
}

/** Y-m-d for (year, month, day) with the day clamped to the month's length;
 *  month may be outside 1..12 (it is normalized). */
function imp_ymd(int $y, int $m, int $d): string {
    $y += intdiv($m - 1 - (($m - 1) % 12 + 12) % 12, 12);
    $m = (($m - 1) % 12 + 12) % 12 + 1;
    $last = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
    return sprintf('%04d-%02d-%02d', $y, $m, max(1, min($d, $last)));
}

/** "Block 7 Lot 5, Phase 1, The Mandara" — also the property_units label. */
function imp_property_address(string $blk, string $lot, string $phase, string $project): string {
    $blockLot = trim(($blk !== '' ? 'Block ' . $blk : '') . ($lot !== '' ? ' Lot ' . $lot : ''));
    $phaseText = $phase === '' ? '' : (preg_match('/^\d+[A-Z]?$/i', $phase) ? 'Phase ' . strtoupper($phase) : $phase);
    return mb_substr(implode(', ', array_filter([$blockLot, $phaseText, $project], fn($s) => $s !== '')), 0, 500);
}

function imp_key(string ...$parts): string {
    return strtolower(preg_replace('/[^a-z0-9]/i', '', implode('|', $parts)));
}

/**
 * Which existing contract a row's buyer+unit key points at, if any.
 * $cands = that key's contracts (id, officer, balance). Priority: this clerk's
 * account with the SAME balance (the very same row on a re-upload) → any of
 * this clerk's accounts → any account. With $allowDup only the exact same-row
 * match counts, so the flag imports a deliberate second listing but can never
 * re-create an account that is already in the system.
 */
function imp_pick_existing(array $cands, array $officer, ?float $balance, bool $allowDup, array $claimed = []): ?int {
    $exact = null; $sameOfficer = null; $any = null;
    foreach ($cands as $c) {
        // An account an earlier row of this file already matched is not
        // matched again: a buyer the Excel lists twice is two accounts.
        if (isset($claimed[(int)$c['id']])) continue;
        $any = (int)$c['id'];
        if ((string)$c['officer'] !== (string)$officer['id']) continue;
        $sameOfficer = (int)$c['id'];
        if ($exact === null && $balance !== null && $c['balance'] !== null
            && abs(round((float)$c['balance'], 2) - round($balance, 2)) < 0.005) {
            $exact = (int)$c['id'];
        }
    }
    if ($allowDup) return $exact;
    return $exact ?? $sameOfficer ?? $any;
}

function imp_financing(string $raw): string {
    $u = strtoupper(trim($raw));
    $u = str_replace('DEFFERED', 'DEFERRED', $u);
    if (in_array($u, ['IN HOUSE', 'INHOUSE', 'IN HOUSE FINANCING', 'IN-HOUSE FINANCING'], true)) return 'IN-HOUSE';
    if (in_array($u, ['PAG-IBIG', 'PAGIBIG', 'PAG-IBIG FINANCING', 'PAG IBIG'], true)) return 'HDMF';
    return $u;
}

function imp_bank(string $financing): ?string {
    if ($financing === '') return null;
    if ($financing === 'HDMF') return 'Pag-IBIG';
    if (strpos($financing, 'IN-HOUSE') !== false) return 'In-House';
    if (strpos($financing, 'DEFERRED') !== false) return 'Deferred';
    if ($financing === 'BANK') return 'Bank';
    return $financing;
}

function imp_phone(string $raw): ?string {
    $d = preg_replace('/\D/', '', $raw);
    if ($d === '') return '';
    if (strlen($d) === 12 && strpos($d, '63') === 0) $d = '0' . substr($d, 2);
    if (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
    return (strlen($d) === 11 && strpos($d, '09') === 0) ? $d : null;
}

/**
 * Contact details for one import row. An explicit clerk override wins — even
 * when blank, so a clerk can clear what the workbook supplied — otherwise the
 * workbook's "Buyer's Email" / "Buyer's Cellphone" cells are used. Values are
 * stored as supplied: the import does not check email or phone formats.
 */
function imp_contact(array $ov, array $r): array {
    return [
        'email' => (string)(array_key_exists('email', $ov) ? $ov['email'] : ($r['email'] ?? '')),
        'phone' => trim((string)(array_key_exists('phone', $ov) ? $ov['phone'] : ($r['phone'] ?? ''))),
    ];
}

/** Load the uploading clerk; they must exist, be a clerk, and have a code. */
function imp_officer(PDO $pdo, string $officerId): array {
    if ($officerId === '') imp_fail('officerId is required.');
    $st = $pdo->prepare('SELECT id, full_name, role, officer_code FROM officers WHERE id = ? LIMIT 1');
    $st->execute([$officerId]);
    $o = $st->fetch();
    if (!$o) imp_fail('Your officer account was not found.', 403);
    if (strtolower(trim((string)$o['role'])) !== 'clerk') imp_fail('Only clerk accounts can import their collection accounts.', 403);
    return $o;
}

/**
 * Map + validate every row. Returns ['cutoff'=>..., 'rows'=>[...]] where each
 * row carries the computed contract values plus level ok|warn|error.
 */
/**
 * $overrides["<n>"] may carry clerk-entered fixes for a row: name, property,
 * balance, monthly, firstDue (Y-m-d), allowDuplicate. They replace what the
 * Excel gave and the row is re-validated, so a skipped row (e.g. no buyer name,
 * or a deliberate duplicate from the Review / Edit panel) can be imported.
 */
function imp_analyze(PDO $pdo, array $officer, array $headers, array $rows, array $overrides = []): array {
    $code = strtoupper(trim((string)($officer['officer_code'] ?? '')));
    if ($code === '') {
        imp_fail('Your account has no Officer Code yet. Ask the admin to set it (Employees → Edit Clerk) to the code used in the Excel "Collection Officer" column, e.g. AJ.');
    }

    $H = array_map('imp_norm_header', $headers);
    $find = function (string $name, int $after = -1) use ($H): ?int {
        foreach ($H as $i => $h) if ($i > $after && $h === $name) return $i;
        return null;
    };

    // Cutoff = the LAST "AR Balance as of <Month> <Year>" column.
    $arIdx = null; $cutY = 0; $cutM = 0;
    foreach ($H as $i => $h) {
        if (preg_match('/^AR BALANCE AS OF ([A-Z]+)\.? (\d{4})$/', $h, $m)) {
            $mon = IMP_MONTHS[substr($m[1], 0, 3)] ?? 0;
            if ($mon) { $arIdx = $i; $cutY = (int)$m[2]; $cutM = $mon; }
        }
    }
    if ($arIdx === null) imp_fail('Could not find an "AR Balance as of <Month> <Year>" column. Is this the collection officer workbook?');

    $c = [
        'code'       => $find('AJ CODE'),
        'buyer'      => $find('BUYERS CODE'),
        'branch'     => $find('BRANCH'),
        'company'    => $find('COMPANY'),
        'officer'    => $find('COLLECTION OFFICER'),
        'rsDate'     => $find('RS DATE'),
        'recv'       => $find('RECEIVABLE STATUS'),
        'name'       => (function () use ($H) {
            foreach ($H as $i => $h) if (strpos($h, 'BUYER') === 0 && strpos($h, 'NAME') !== false) return $i;
            return null;
        })(),
        'financing'  => $find('FINANCING'),
        'project'    => $find('PROJECT'),
        'phase'      => $find('PHASE'),
        'blk'        => $find('BLK'),
        'lot'        => $find('LOT'),
        'dueDay'     => $find('DUE DATE'),
        'pdc'        => $find('PDC'),
        'sales'      => $find('SALES OFFICER'),
        'concern'    => $find('PAST DUE CONCERNS'),
        'status'     => $find('STATUS'),
        'remarks'    => $find('REMARKS'),
        'collType'   => $find('FOR COLLECTION'),
        'lastPaid'   => $find('LAST DUE DATE PAID'),
        'actualDue'  => null, 'arrears' => null, 'collected' => null, 'payDate' => null, 'invoice' => null,
        'email'      => null, 'phone' => null,
    ];
    // Contact columns are spelled a few ways across officer workbooks.
    foreach ($H as $i => $h) {
        if ($c['email'] === null && preg_match("/^BUYER'?S?\\s*E-?MAIL/", $h)) $c['email'] = $i;
        if ($c['phone'] === null && preg_match("/^BUYER'?S?\\s*(CELL|MOBILE|CONTACT)/", $h)) $c['phone'] = $i;
    }
    foreach ($H as $i => $h) {
        if ($i <= $arIdx) continue;
        if ($c['actualDue'] === null && strpos($h, 'ACTUAL DUE') === 0) $c['actualDue'] = $i;
        if ($c['arrears'] === null && $h === 'ARREARS') $c['arrears'] = $i;
        if ($c['collected'] === null && $h === 'AMOUNT COLLECTED') $c['collected'] = $i;
        if ($c['payDate'] === null && $h === 'DATE OF PAYMENT') $c['payDate'] = $i;
        if ($c['invoice'] === null && $h === 'INVOICE NO.') $c['invoice'] = $i;
    }
    foreach (['name', 'project', 'actualDue'] as $req) {
        if ($c[$req] === null) imp_fail('The workbook is missing a required column (' . $req . ').');
    }

    // Monthly columns JAN..DEC, repeated: the first set is the cutoff year.
    $monthCols = [];
    foreach ($H as $i => $h) {
        if (isset(IMP_MONTHS[$h]) && strlen($h) === 3) $monthCols[] = $i;
    }
    $cutoffMonthPos = $cutM - 1; // position inside $monthCols
    // "Actual due <earlier month>" columns (before the cutoff block).
    $prevDueCols = [];
    foreach ($H as $i => $h) if ($i < $arIdx && strpos($h, 'ACTUAL DUE') === 0) $prevDueCols[] = $i;

    // Unique display labels for the raw-row JSON (headers repeat).
    $labels = []; $seen = [];
    foreach ($headers as $i => $h) {
        $base = trim((string)$h) !== '' ? trim(preg_replace('/\s+/', ' ', (string)$h)) : ('Column ' . ($i + 1));
        $seen[$base] = ($seen[$base] ?? 0) + 1;
        $labels[$i] = $seen[$base] > 1 ? $base . ' (' . $seen[$base] . ')' : $base;
    }

    // Existing contracts, for "already imported" detection. One buyer+unit key
    // can hold several contracts (the Excel lists an account twice and
    // allowDuplicate imports it again), so every candidate is kept with its
    // officer and balance for imp_pick_existing().
    $existingByCode = []; $existingByKey = [];
    foreach ($pdo->query('SELECT id, client_name, property_address, legacy_code, officer_id, opening_balance FROM contracts') as $e) {
        if (trim((string)$e['legacy_code']) !== '') $existingByCode[strtoupper(trim((string)$e['legacy_code']))] = (int)$e['id'];
        $existingByKey[imp_key((string)$e['client_name'], (string)$e['property_address'])][] = [
            'id' => (int)$e['id'],
            'officer' => (string)$e['officer_id'],
            'balance' => $e['opening_balance'] !== null ? (float)$e['opening_balance'] : null,
        ];
    }

    // Re-uploads: what an existing imported account holds now, so a row that
    // is already in the system becomes an UPDATE (Excel wins) instead of an error.
    $existingInfo = [];
    foreach ($pdo->query('SELECT id, officer_id, is_legacy, opening_balance, opening_balance_as_of, monthly_amortization,
                                 needs_monthly, start_date, account_status, account_remarks, account_class, account_class_source, email, cellphone_number, legacy_data,
                                 removed_by_batch
                          FROM contracts WHERE is_legacy = 1') as $e) {
        $existingInfo[(int)$e['id']] = $e;
    }
    $postedCount = [];   // contract id => payments posted in the system (not from the Excel)
    $importedPays = [];  // contract id => 'Imported (Excel)' payments
    foreach ($pdo->query('SELECT id, contract_id, amount, date_collected, or_number, payment_method FROM payments ORDER BY id') as $p) {
        if (!preg_match('/(\d+)\s*$/', (string)$p['contract_id'], $m)) continue;
        $cid = (int)$m[1];
        if ((string)$p['payment_method'] === 'Imported (Excel)') $importedPays[$cid][] = $p;
        else $postedCount[$cid] = ($postedCount[$cid] ?? 0) + 1;
    }
    $cutFirstDay = imp_ymd($cutY, $cutM, 1);
    $cutLastDay = date('Y-m-t', strtotime($cutFirstDay));

    // Bank default rates (snapshotted like the New Contract form does).
    $rates = [];
    try {
        foreach ($pdo->query('SELECT bank_name, annual_rate FROM bank_rates') as $r) $rates[strtolower((string)$r['bank_name'])] = (float)$r['annual_rate'];
    } catch (Throwable $e) { /* table may not exist yet */ }

    // Canonical project spelling inside this file ("VIA VERDE STO. TOMAS" ==
    // "Via Verde-Sto.Tomas"): prefer the first mixed-case spelling.
    $projectCanon = [];
    foreach ($rows as $r) {
        $p = imp_str($r['cells'][$c['project']] ?? '');
        if ($p === '') continue;
        $k = imp_key($p);
        $mixed = $p !== strtoupper($p);
        if (!isset($projectCanon[$k]) || ($mixed && !$projectCanon[$k]['mixed'])) {
            $projectCanon[$k] = ['name' => $mixed ? $p : ucwords(strtolower($p)), 'mixed' => $mixed];
        }
    }

    $cell = function (array $cells, ?int $idx) { return $idx === null ? null : ($cells[$idx] ?? null); };

    $out = [];
    $seenKeys = [];
    $claimed = []; // existing contract id => matched by an earlier row of this file
    $otherOfficers = []; // code => row count (consolidated workbooks hold every clerk)
    foreach ($rows as $r) {
        $n = (int)($r['n'] ?? 0);
        $cells = is_array($r['cells'] ?? null) ? array_values($r['cells']) : [];
        $issues = []; $errors = []; $info = [];

        $name = imp_str($cell($cells, $c['name']));
        // Skip fully blank lines silently.
        $nonEmpty = array_filter($cells, fn($v) => imp_str($v) !== '');
        if (!$nonEmpty) continue;

        // Rows of other collection officers are not this clerk's: skip them
        // quietly (counted for the preview) instead of listing them as errors.
        $rowOfficerEarly = strtoupper(imp_str($cell($cells, $c['officer'])));
        if ($rowOfficerEarly !== '' && $rowOfficerEarly !== $code) {
            $otherOfficers[$rowOfficerEarly] = ($otherOfficers[$rowOfficerEarly] ?? 0) + 1;
            continue;
        }

        $legacyCode = strtoupper(imp_str($cell($cells, $c['code'])));
        $projectRaw = imp_str($cell($cells, $c['project']));
        $project = $projectRaw !== '' ? ($projectCanon[imp_key($projectRaw)]['name'] ?? $projectRaw) : '';
        $phase = imp_str($cell($cells, $c['phase']));
        $blk = imp_str($cell($cells, $c['blk']));
        $lot = imp_str($cell($cells, $c['lot']));
        $propertyAddress = imp_property_address($blk, $lot, $phase, $project);

        $financing = imp_financing(imp_str($cell($cells, $c['financing'])));
        $bank = imp_bank($financing);
        $rowOfficer = strtoupper(imp_str($cell($cells, $c['officer'])));
        $status = imp_str($cell($cells, $c['status']));
        $remarks = imp_str($cell($cells, $c['remarks']));
        $concern = imp_str($cell($cells, $c['concern']));

        // Contact details from the workbook, stored exactly as supplied (the
        // clerk can correct them in the preview). No email/phone formatting or
        // format checks here.
        $email = (string)($r['email'] ?? '');
        $phone = (string)($r['phone'] ?? '');

        $ov = is_array($overrides[(string)$n] ?? null) ? $overrides[(string)$n] : [];
        $manual = [];
        // Review / Edit in the skipped-rows panel can supply the identifier and
        // unit by hand (blank-name rows) before the row is re-validated.
        if (($ovName = imp_str($ov['name'] ?? '')) !== '') {
            $name = $ovName;
            $manual['name'] = $ovName;
        }
        if (($ovProperty = imp_str($ov['property'] ?? '')) !== '') {
            $propertyAddress = $ovProperty;
            $manual['property'] = $ovProperty;
        }
        // Status chosen in the skipped-row Review / Edit panel: stamp it on
        // the account created at commit (via the same class/audit fields the
        // ACCOUNTS status pages use).
        $accountClass = strtoupper(imp_str($ov['accountClass'] ?? ''));
        if (!in_array($accountClass, ['ONGOING', 'FINISHED', 'CANCELLED', 'REVIEW'], true)) $accountClass = '';
        $soft = 0; // errors the clerk can fix by entering balance / monthly / first due
        $missingBalance = false; $missingMonthly = false;

        $balance = imp_num($cell($cells, $arIdx));
        $ovBalance = imp_num($ov['balance'] ?? null);
        if ($ovBalance !== null && $ovBalance > 0) { $balance = $ovBalance; $manual['balance'] = round($ovBalance, 2); $info[] = 'Balance entered by you (Excel: ' . number_format((float)imp_num($cell($cells, $arIdx)), 2) . ').'; }
        $actualDue = imp_num($cell($cells, $c['actualDue'])) ?? 0.0;
        $arrears = imp_num($cell($cells, $c['arrears'])) ?? 0.0;
        $lastPaid = imp_date($cell($cells, $c['lastPaid']));
        $rsDate = imp_date($cell($cells, $c['rsDate']));

        if ($name === '') $errors[] = 'No buyer name.';
        if ($rowOfficer === '') {
            $issues[] = 'No Collection Officer — will be assigned to you.';
        }
        $missingBalance = ($balance === null || $balance <= 0.009);
        if ($missingBalance) { $errors[] = 'No AR balance as of the cutoff (zero or blank) — enter the balance if there is still something to collect.'; $soft++; }
        if ($missingBalance) $accountClass = 'ONGOING';
        if ($project === '') $issues[] = 'No project.';
        if ($actualDue < 0) { $issues[] = 'Negative Actual due ignored.'; $actualDue = 0.0; }
        if ($arrears < 0) { $issues[] = 'Negative ARREARS ignored.'; $arrears = 0.0; }

        // Monthly amortization.
        $monthVals = array_map(fn($i) => imp_num($cells[$i] ?? null) ?? 0.0, $monthCols);
        $monthCol = $monthVals[$cutoffMonthPos] ?? 0.0;
        $monthly = 0.0; $onHold = false;
        if ($actualDue > 0.009) {
            $monthly = $actualDue;
            if ($monthCol > 0.009 && abs($monthCol - $actualDue) > 1) {
                $info[] = 'Month column shows ' . number_format($monthCol, 2) . '; using the actual due ' . number_format($actualDue, 2) . '.';
            }
        } elseif ($monthCol > 0.009) {
            $monthly = $monthCol;
        } else {
            for ($i = $cutoffMonthPos + 1; $i < count($monthVals); $i++) {
                if ($monthVals[$i] > 0.009) { $monthly = $monthVals[$i]; break; }
            }
            // An earlier month's "Actual due" (e.g. October's) — accounts paid
            // ahead often have no amount in the cutoff month columns.
            if ($monthly <= 0.009) {
                foreach (array_reverse($prevDueCols) as $i) {
                    $v = imp_num($cells[$i] ?? null) ?? 0.0;
                    if ($v > 0.009) { $monthly = $v; $info[] = 'Monthly taken from an earlier month\'s actual due.'; break; }
                }
            }
            if ($monthly <= 0.009) {
                for ($i = min($cutoffMonthPos, count($monthVals) - 1); $i >= 0; $i--) {
                    if ($monthVals[$i] > 0.009) { $monthly = $monthVals[$i]; $onHold = true; break; }
                }
            }
        }
        $ovMonthly = imp_num($ov['monthly'] ?? null);
        if ($ovMonthly !== null && $ovMonthly > 0) {
            $monthly = $ovMonthly; $onHold = false;
            $manual['monthly'] = round($ovMonthly, 2);
            $info[] = 'Monthly entered by you.';
        }
        $monthly = round($monthly, 2);
        $missingMonthly = ($monthly <= 0.009);
        if ($missingMonthly) { $errors[] = 'No monthly amount in the Excel — enter the monthly amount (and first due date) to import it.'; $soft++; }
        $paidAhead = $lastPaid !== null && $lastPaid >= imp_ymd($cutY, $cutM, 1);
        if ($onHold && !$paidAhead) {
            $issues[] = 'No dues since earlier this year' . ($status !== '' ? ' (' . $status . ')' : '') . '. It will become due monthly again from the first due date shown.';
        }
        // A lasting change of amount: the final amount in the month columns
        // differs and every later non-zero month keeps it. (The second year
        // often just repeats the first year's January bump — ignored.)
        $later = array_values(array_filter(array_slice($monthVals, $cutoffMonthPos + 1), fn($v) => $v > 0.009));
        if ($monthly > 0.009 && $later) {
            $final = end($later);
            $from = null; $runLength = 0;
            for ($i = count($monthVals) - 1; $i > $cutoffMonthPos; $i--) {
                if ($monthVals[$i] <= 0.009) continue;
                if (abs($monthVals[$i] - $final) > 0.01) break;
                $from = $i; $runLength++;
            }
            // A single trailing odd amount is just the last (balance) payment.
            if (abs($final - $monthly) > 1 && $runLength >= 2) {
                $fromLabel = $from !== null ? date('M Y', mktime(0, 0, 0, ($from % 12) + 1, 1, $cutY + intdiv($from, 12))) : 'later';
                $issues[] = 'The Excel changes the monthly amount to ' . number_format($final, 2) . ' from ' . $fromLabel . '. The system uses ' . number_format($monthly, 2) . ' for every month — update the account when it changes.';
            }
        }

        // Due day of month.
        $dueDayNum = imp_num($cell($cells, $c['dueDay']));
        $dueDay = ($dueDayNum !== null && $dueDayNum >= 1 && $dueDayNum <= 31) ? (int)$dueDayNum : 0;
        if ($dueDay === 0) {
            $dueDay = $lastPaid ? (int)substr($lastPaid, 8, 2) : ($rsDate ? (int)substr($rsDate, 8, 2) : 1);
            $issues[] = 'No due day; using day ' . $dueDay . '.';
        }

        // First unpaid installment.
        $cutoffDue = imp_ymd($cutY, $cutM, $dueDay);
        $arrearsMonths = 0;
        if ($actualDue > 0.009 || $arrears > 0.009) {
            if ($arrears > 0.009 && $monthly > 0.009) $arrearsMonths = max(1, (int)round($arrears / $monthly));
            $fy = $cutY; $fm = $cutM - $arrearsMonths;
            if ($arrearsMonths > 0) $info[] = 'Arrears of ' . number_format($arrears, 2) . ' ≈ ' . $arrearsMonths . ' month' . ($arrearsMonths > 1 ? 's' : '') . ' overdue.';
        } elseif ($lastPaid && $lastPaid >= $cutoffDue) {
            $fy = (int)substr($lastPaid, 0, 4); $fm = (int)substr($lastPaid, 5, 2) + 1;
            $info[] = 'Paid in advance up to ' . $lastPaid . '.';
        } else {
            $fy = $cutY; $fm = $cutM + 1;
        }
        $firstDue = imp_ymd($fy, $fm, $dueDay);
        $startDate = imp_ymd($fy, $fm - 1, $dueDay);
        $ovFirst = imp_date($ov['firstDue'] ?? null);
        if ($ovFirst) {
            [$oy, $om, $od] = array_map('intval', explode('-', $ovFirst));
            $firstDue = $ovFirst;
            $startDate = imp_ymd($oy, $om - 1, $od);
            $arrearsMonths = 0;
            $manual['firstDue'] = $ovFirst;
            $info[] = 'First due date entered by you.';
            if ($ovFirst < imp_ymd($cutY, $cutM, 1)) {
                $issues[] = 'The first due date you entered (' . $ovFirst . ') is before ' . date('F Y', mktime(0, 0, 0, $cutM, 1, $cutY))
                    . ' — every month from then until now will show as OVERDUE. Leave it blank to use the Excel\'s schedule.';
            }
        }

        $terms = 0;
        if ($balance !== null && $balance > 0.009 && $monthly > 0.009) {
            $terms = max(1, (int)ceil(round($balance / $monthly, 6)));
            if ($terms > 360) $issues[] = 'Very long remaining term (' . $terms . ' months) — check if the balance includes a bank/Pag-IBIG loan.';
        }

        // Collection already recorded for the cutoff month.
        $payment = null;
        $collected = imp_num($cell($cells, $c['collected'])) ?? 0.0;
        if ($collected > 0.009) {
            $dates = array_filter(array_map('imp_date', preg_split('/\s*,\s*/', imp_str($cell($cells, $c['payDate'])))));
            $payDate = $dates ? end($dates) : null;
            if (!$payDate) { $payDate = $cutoffDue; $issues[] = 'Payment date unreadable; using ' . $cutoffDue . '.'; }
            // The Excel reports it as a cutoff-month collection: keep it inside
            // that month so monthly collection totals equal the workbook.
            $cutFirst = imp_ymd($cutY, $cutM, 1);
            if ($payDate < $cutFirst) { $issues[] = 'Payment dated ' . $payDate . ' is listed as a ' . date('F', strtotime($cutFirst)) . ' collection; recorded on ' . $cutFirst . '.'; $payDate = $cutFirst; }
            $cutLast = date('Y-m-t', strtotime($cutFirst));
            if ($payDate > $cutLast) { $issues[] = 'Payment dated ' . $payDate . ' is listed as a ' . date('F', strtotime($cutFirst)) . ' collection; recorded on ' . $cutLast . '.'; $payDate = $cutLast; }
            $inv = imp_str($cell($cells, $c['invoice']));
            $orNumber = (preg_match('/\d/', $inv) && !preg_match('/for\s*or/i', $inv)) ? mb_substr($inv, 0, 100) : 'FOR OR';
            $payment = ['amount' => round($collected, 2), 'date' => $payDate, 'orNumber' => $orNumber];
            if (!$missingBalance && $balance !== null && $collected > $balance + 0.009) $errors[] = 'Collected amount is larger than the AR balance.';
        }

        // Duplicates: inside the file, then against the database.
        // overrides["<n>"].allowDuplicate: the Excel deliberately lists the same
        // buyer + unit more than once (kept so system totals equal the Excel);
        // only an identical legacy code, or this clerk's own account with the
        // same balance (a re-upload of that very row), still counts as
        // "already imported".
        $allowDup = !empty($ov['allowDuplicate']);
        $dupKey = imp_key($name, $project, $blk, $lot);
        $existingId = null;
        $dupInFile = false; $otherClerk = false; $byLegacyCode = false;
        if (isset($seenKeys[$dupKey]) && !$allowDup) {
            $dupInFile = true;
            $errors[] = 'Duplicate of row ' . $seenKeys[$dupKey] . ' (same buyer and unit).';
        } elseif (!isset($seenKeys[$dupKey])) {
            $seenKeys[$dupKey] = $n;
        }
        if ($legacyCode !== '' && isset($existingByCode[$legacyCode])) { $existingId = $existingByCode[$legacyCode]; $byLegacyCode = true; }
        else $existingId = imp_pick_existing($existingByKey[imp_key($name, $propertyAddress)] ?? [], $officer, $balance, $allowDup, $claimed);
        // Original row, nothing dropped.
        $raw = [];
        foreach ($cells as $i => $v) {
            $s = imp_str($v);
            if ($s !== '') $raw[$labels[$i] ?? ('Column ' . ($i + 1))] = is_int($v) || is_float($v) ? $v : $s;
        }

        // Already in the system: re-uploading the workbook UPDATES the account
        // (AR balance, monthly and the Excel's collection) — the Excel wins.
        $update = null;
        if ($existingId !== null) {
            $ex = $existingInfo[$existingId] ?? null;
            $exAsOf = $ex ? substr((string)$ex['opening_balance_as_of'], 0, 7) . '-01' : '';
            if (!$ex) {
                $errors[] = 'Already in the system as CON-' . $existingId . ' (entered by hand, not imported) — update it from the Clients page.';
            } elseif ((string)$ex['officer_id'] !== (string)$officer['id']) {
                $otherClerk = true;
                $errors[] = 'Already in the system as CON-' . $existingId . ' under another clerk.';
            } elseif ($exAsOf === '-01' || $exAsOf > $cutFirstDay) {
                $errors[] = 'CON-' . $existingId . ' already has a newer balance (as of ' . ($exAsOf !== '-01' ? date('F Y', strtotime($exAsOf)) : '?') . ') than this file.';
            } elseif (!empty($postedCount[$existingId])) {
                $errors[] = 'CON-' . $existingId . ' has ' . $postedCount[$existingId] . ' payment(s) posted in the system since the import — the Excel cannot overwrite it. Update it from the Clients page.';
            } else {
                $mode = $exAsOf === $cutFirstDay ? 'same' : 'newer';
                $changes = [];
                // Taken out by an earlier upload whose Excel no longer listed it:
                // this file lists it again, so it comes back (never "no change").
                if (ihc_is_removed_contract($ex)) $changes[] = 'Back in this file — returns to the reports (was taken out by batch #' . (int)$ex['removed_by_batch'] . ').';
                $peso = fn($v) => number_format((float)$v, 2);
                $newBal = $balance !== null ? round($balance, 2) : 0.0;
                $oldBal = round((float)$ex['opening_balance'], 2);
                if ($mode === 'newer') $changes[] = 'Balance moves to ' . date('F Y', strtotime($cutFirstDay)) . ' (was as of ' . date('F Y', strtotime($exAsOf)) . ').';
                if (abs($newBal - $oldBal) > 0.009) $changes[] = 'AR balance ' . $peso($oldBal) . ' → ' . $peso($newBal) . '.';
                $oldMo = $ex['monthly_amortization'] !== null ? round((float)$ex['monthly_amortization'], 2) : 0.0;
                if (abs($monthly - $oldMo) > 0.009) $changes[] = 'Monthly ' . $peso($oldMo) . ' → ' . $peso($monthly) . '.';
                if (substr((string)$ex['start_date'], 0, 10) !== $startDate) {
                    $changes[] = 'First due ' . date('Y-m-d', strtotime(substr((string)$ex['start_date'], 0, 10) . ' +1 month')) . ' → ' . $firstDue . '.';
                }
                $oldEmail = (string)$ex['email'];
                if ($email !== '' && $email !== $oldEmail) $changes[] = 'Email ' . ($oldEmail !== '' ? $oldEmail : 'none') . ' → ' . $email . '.';
                $oldPhone = (string)$ex['cellphone_number'];
                if ($phone !== '' && $phone !== $oldPhone) $changes[] = 'Cellphone ' . ($oldPhone !== '' ? $oldPhone : 'none') . ' → ' . $phone . '.';
                $oldClass = strtoupper(trim((string)($ex['account_class'] ?? '')));
                if ($accountClass !== '' && $accountClass !== $oldClass) {
                    $changes[] = 'Account status ' . ($oldClass !== '' ? $oldClass : 'unclassified') . ' → ' . $accountClass . '.';
                } elseif ($accountClass === '' && $oldClass !== '' && (string)($ex['account_class_source'] ?? '') === 'import') {
                    $changes[] = 'Account status ' . $oldClass . ' (set by an earlier import) → unclassified.';
                }
                // The Excel's collection for this month vs the imported one.
                $inMonth = array_values(array_filter($importedPays[$existingId] ?? [], fn($p) => (string)$p['date_collected'] >= $cutFirstDay && substr((string)$p['date_collected'], 0, 10) <= $cutLastDay));
                $oldPaid = array_sum(array_map(fn($p) => (float)$p['amount'], $inMonth));
                $samePay = $payment
                    ? (count($inMonth) === 1 && abs((float)$inMonth[0]['amount'] - $payment['amount']) < 0.01
                        && substr((string)$inMonth[0]['date_collected'], 0, 10) === $payment['date'] && (string)$inMonth[0]['or_number'] === $payment['orNumber'])
                    : !$inMonth;
                if (!$samePay) {
                    $changes[] = $payment
                        ? 'Collected ' . $peso($oldPaid) . ' → ' . $peso($payment['amount']) . ' (' . $payment['date'] . ', ' . $payment['orNumber'] . ').'
                        : 'Collected ' . $peso($oldPaid) . ' → none (the Excel has no collection).';
                }
                // Same rule as $needsMonthly below: a "Duplicate of row" error is
                // dropped there for a needs-monthly row (a buyer the Excel lists
                // twice), so it must not count here either.
                $errNeeds = ($missingMonthly && !$missingBalance && $name !== '' && !$byLegacyCode)
                    ? array_filter($errors, fn($e) => !($dupInFile && str_starts_with($e, 'Duplicate of row ')))
                    : $errors;
                $becomesNeeds = $errNeeds && count($errNeeds) === $soft && !$missingBalance && $missingMonthly;
                if ((int)$ex['needs_monthly'] !== ($becomesNeeds ? 1 : 0)) {
                    $changes[] = $becomesNeeds ? 'Becomes "Needs monthly".' : 'No longer "Needs monthly".';
                }
                $oldRaw = json_decode((string)$ex['legacy_data'], true) ?: [];
                if (!$changes && $oldRaw != $raw) $changes[] = 'Other Excel details changed (due, arrears, status…).';
                $update = ['contractId' => $existingId, 'mode' => $mode, 'changes' => $changes, 'unchanged' => !$changes,
                           'paymentChanged' => !$samePay,
                           'replacePaymentIds' => $samePay ? [] : array_map(fn($p) => (int)$p['id'], $inMonth)];
                $info[] = $changes
                    ? 'Already in the system as CON-' . $existingId . ' — will be UPDATED from this file: ' . implode(' ', $changes)
                    : 'Already in the system as CON-' . $existingId . ' — no changes in this file.';
            }
        }

        // No monthly amount in the Excel means a "Needs monthly" account, not
        // a skipped row — even when the same buyer also
        // appears again in this file or under another clerk (consolidated
        // workbooks list such an account in more than one officer's
        // section; the Nov 2026 CASIA rows are the deliberate
        // double-listing). Hard blockers stay skipped: no buyer name, a
        // collection larger than the balance, a legacy-code match, or an
        // existing account that cannot be updated (hand-entered, newer
        // balance, payments posted since) keep their errors above. A
        // missing AR balance is also untouched here (see below).
        if ($missingMonthly && !$missingBalance && $name !== '' && !$byLegacyCode) {
            $errBefore = count($errors);
            $errors = array_values(array_filter($errors, fn($e) => !($dupInFile && str_starts_with($e, 'Duplicate of row ')) && !($otherClerk && str_contains($e, ' under another clerk.'))));
            if ($otherClerk && count($errors) !== $errBefore) $existingId = null; // import this officer's floating copy as new
        }

        // Blocked only by amounts the clerk can fix in the preview / batch
        // verification: still imported into the FOR_VERIFICATION batch so the
        // account and its Excel row are in the system to be completed, but:
        //  - missing monthly (balance present) -> flagged "Needs monthly"
        //    (no schedule, dues or reminders until the monthly is entered);
        //  - missing AR balance -> NOT flagged needs_monthly; imported at
        //    ₱0 for verification and completed there (balance, plus monthly
        //    when both are missing) via the batch Review / Edit panel. A
        //    zero/blank balance is classified as Floating (ONGOING) above.
        $fixable = $errors && count($errors) === $soft;
        $needsMonthly = false;
        if ($fixable && !$missingBalance && $missingMonthly) {
            $needsMonthly = true;
            foreach ($errors as $e) $issues[] = 'Imports as "Needs monthly": ' . $e;
            $errors = [];
        } elseif ($fixable && $missingBalance) {
            $issues[] = 'No AR balance at the cutoff — imports as Floating (ONGOING). Any collection recorded for the cutoff month is kept.';
            $errors = [];
        }

        $level = $errors ? 'error' : ($issues ? 'warn' : 'ok');
        if ($existingId !== null) $claimed[(int)$existingId] = true;
        $out[] = [
            'n' => $n,
            'level' => $level,
            'errors' => $errors,
            'issues' => $issues,
            'info' => $info,
            'legacyCode' => $legacyCode !== '' ? mb_substr($legacyCode, 0, 30) : null,
            'buyerCode' => imp_str($cell($cells, $c['buyer'])) ?: null,
            'clientName' => mb_substr($name, 0, 255),
            'accountClass' => $accountClass,
            'propertyAddress' => mb_substr($propertyAddress, 0, 500),
            'project' => $project,
            'phase' => $phase,
            'block' => $blk,
            'lot' => $lot,
            'company' => strtoupper(imp_str($cell($cells, $c['company']))) ?: null,
            'branch' => ($b = imp_str($cell($cells, $c['branch']))) !== '' ? ucwords(strtolower($b)) : null,
            'financing' => $financing !== '' ? $financing : null,
            'bank' => $bank,
            'annualRate' => $bank !== null && isset($rates[strtolower($bank)]) ? $rates[strtolower($bank)] : null,
            'receivableStatus' => imp_str($cell($cells, $c['recv'])) ?: null,
            'collectionType' => imp_str($cell($cells, $c['collType'])) ?: null,
            'salesOfficer' => imp_str($cell($cells, $c['sales'])) ?: null,
            'rsDate' => $rsDate,
            'pdc' => strtoupper(imp_str($cell($cells, $c['pdc']))) ?: null,
            'status' => $status !== '' ? mb_substr($status, 0, 100) : null,
            'remarks' => mb_substr(implode(' · ', array_filter([$remarks, $concern])), 0, 255) ?: null,
            'openingBalance' => $balance !== null ? round($balance, 2) : null,
            'monthly' => $monthly,
            'terms' => $terms,
            'arrears' => round($arrears, 2),
            'arrearsMonths' => $arrearsMonths,
            'firstDue' => $firstDue,
            'startDate' => $startDate,
            'payment' => $payment,
            'existingContractId' => $existingId,
            // Set when the row will update that existing account instead.
            'update' => $update,
            // Blocked only by amounts the clerk can type in the preview
            // (missing balance and/or missing monthly).
            'fixable' => $fixable,
            'needsMonthly' => $needsMonthly,
            'projection' => ihc_projection_from_raw($raw, $cutY),
            'manual' => $manual ?: null,
            'collectionOfficer' => $rowOfficer !== '' ? $rowOfficer : null,
            'email' => $email,
            'phone' => $phone,
            'raw' => $raw,
        ];
    }

    // This clerk's imported accounts that the file does NOT list (a newer
    // workbook dropped them). Listed for the clerk, who chooses at commit which
    // ones to take out of the reports; nothing happens to them otherwise.
    // Accounts with a balance newer than this file are left alone, and a file
    // with none of this clerk's rows lists nothing (wrong file, not "all gone").
    $missing = [];
    if ($out) {
        $inFile = [];
        foreach ($out as $r) if ($r['existingContractId']) $inFile[(int)$r['existingContractId']] = true;
        $st = $pdo->prepare('SELECT id, client_name, property_address, legacy_code, opening_balance, opening_balance_as_of,
                                    monthly_amortization, import_batch_id
                             FROM contracts WHERE officer_id = ? AND is_legacy = 1 AND removed_by_batch IS NULL ORDER BY client_name, id');
        $st->execute([(string)$officer['id']]);
        foreach ($st->fetchAll() as $c) {
            $cid = (int)$c['id'];
            if (isset($inFile[$cid])) continue;
            $asOf = $c['opening_balance_as_of'] ? substr((string)$c['opening_balance_as_of'], 0, 7) . '-01' : '';
            if ($asOf !== '' && $asOf > $cutFirstDay) continue;
            $missing[] = [
                'contractId' => $cid,
                'clientName' => (string)$c['client_name'],
                'propertyAddress' => (string)$c['property_address'],
                'legacyCode' => $c['legacy_code'],
                'balance' => $c['opening_balance'] !== null ? (float)$c['opening_balance'] : null,
                'asOf' => $c['opening_balance_as_of'],
                'monthly' => $c['monthly_amortization'] !== null ? (float)$c['monthly_amortization'] : null,
                'batchId' => $c['import_batch_id'] !== null ? (int)$c['import_batch_id'] : null,
                'postedPayments' => (int)($postedCount[$cid] ?? 0),
            ];
        }
    }

    return [
        'missing' => $missing,
        'cutoff' => [
            'year' => $cutY,
            'month' => $cutM,
            'label' => date('F Y', mktime(0, 0, 0, $cutM, 1, $cutY)),
            'asOf' => sprintf('%04d-%02d-01', $cutY, $cutM),
        ],
        'rows' => $out,
        'otherOfficers' => $otherOfficers,
    ];
}

/** The officer's batch, or a 404. */
function imp_batch(PDO $pdo, int $batchId, string $officerId): array {
    $st = $pdo->prepare('SELECT * FROM import_batches WHERE id = ? LIMIT 1');
    $st->execute([$batchId]);
    $b = $st->fetch();
    if (!$b || (string)$b['officer_id'] !== $officerId || $b['status'] === 'UNDONE') imp_fail('Import batch not found.', 404);
    return $b;
}

/** Payments the import created for a contract (never regular postings). */
function imp_imported_payments(PDO $pdo, int $contractId): array {
    $st = $pdo->prepare(
        "SELECT id, amount, date_collected, or_number FROM payments
         WHERE contract_id IN (?, ?, ?) AND payment_method = 'Imported (Excel)' ORDER BY id"
    );
    $st->execute(['CON-' . $contractId, (string)$contractId, 'IHC-' . $contractId]);
    return $st->fetchAll();
}

/** Human-readable list of anything recorded for these contracts outside the
 *  import (an undo would silently destroy it). */
function imp_post_import_activity(PDO $pdo, array $ids): array {
    if (!$ids) return [];
    $found = [];
    $variants = [];
    foreach ($ids as $id) { $variants[] = 'CON-' . $id; $variants[] = (string)$id; $variants[] = 'IHC-' . $id; }
    $ph = implode(',', array_fill(0, count($variants), '?'));
    $st = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE contract_id IN ($ph) AND payment_method <> 'Imported (Excel)'");
    $st->execute($variants);
    if (($n = (int)$st->fetchColumn()) > 0) $found[] = $n . ' posted payment(s)';
    $in = implode(',', array_map('intval', $ids));
    foreach ([
        'additional_charges' => 'additional charge(s)',
        'additional_equity_payments' => 'additional equity payment(s)',
        'reservation_fees' => 'reservation fee(s)',
        'holding_fees' => 'holding fee(s)',
    ] as $table => $label) {
        try {
            $n = (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE contract_id IN ($in)")->fetchColumn();
            if ($n > 0) $found[] = $n . ' ' . $label;
        } catch (Throwable $e) { /* table not present */ }
    }
    return $found;
}

/** Keep an account's previous workbook month in legacy_month_snapshots before
 *  its balance moves to a newer month, so Dues for that month stays equal to
 *  the Excel. Collected stays 0 here: that month's cash is still in payments. */
function imp_snapshot_previous_month(PDO $pdo, array $c, string $officerId): ?int {
    // (The table is created by the caller BEFORE its transaction: DDL would
    // silently commit it in MySQL.)
    $first = substr((string)$c['opening_balance_as_of'], 0, 7) . '-01';
    $month = substr($first, 0, 7);
    $st = $pdo->prepare('SELECT COUNT(*) FROM legacy_month_snapshots WHERE officer_id = ? AND month = ? AND contract_id = ?');
    $st->execute([$officerId, $month, (int)$c['id']]);
    if ((int)$st->fetchColumn() > 0) return null;
    $L = json_decode((string)($c['legacy_data'] ?? ''), true) ?: [];
    $n = fn($x) => is_numeric($x = preg_replace('/[^0-9.\-]/', '', (string)$x)) ? (float)$x : 0.0;
    $label = 'ACTUAL DUE ' . strtoupper(date('F', strtotime($first)));
    $due = 0.0; $arr = 0.0; $tot = null; $seen = false; $gotArr = false;
    foreach ($L as $key => $v) {
        $K = strtoupper(trim((string)$key));
        if (!$seen) { if ($K === $label) { $seen = true; $due = $n($v); } continue; }
        if (!$gotArr && strpos($K, 'ARREARS') === 0) { $arr = $n($v); $gotArr = true; continue; }
        if (strpos($K, 'TOTAL DUE') === 0) { $tot = $n($v); break; }
    }
    $day = (int)$n($L['Due Date'] ?? 0) ?: (int)substr((string)$c['start_date'], 8, 2) ?: 1;
    $last = date('Y-m-t', strtotime($first));
    $dueDate = substr($first, 0, 8) . sprintf('%02d', min($day, (int)substr($last, 8, 2)));
    $pdo->prepare('INSERT INTO legacy_month_snapshots (officer_id, month, contract_id, legacy_code, client_name, property, account_status,
                   ar_balance, actual_due, arrears, total_due, collected, due_date, pay_date, source_file, row_no)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?,NULL,?,NULL)')
        ->execute([$officerId, $month, (int)$c['id'], $c['legacy_code'] ?: null, (string)$c['client_name'], $c['property_address'],
                   $c['account_status'], (float)$c['opening_balance'], $due, $arr, $tot, $dueDate, 'kept when re-imported']);
    return (int)$pdo->lastInsertId();
}

/** Apply a re-upload to an account that is already in the system (Excel wins):
 *  balance, monthly, terms, first due, Excel details and the month's collection.
 *  Runs inside the caller's transaction. Everything it changes is recorded in
 *  import_batch_updates under the CURRENT batch ($batchId), so undoing that
 *  batch restores the account exactly. The account keeps belonging to the batch
 *  that created it, and that older batch's totals are NOT recomputed: each
 *  batch's figures stay those of its own file. Returns the before/after for the audit. */
function imp_apply_update(PDO $pdo, array $r, array $cutoff, string $officerId, string $officerName, string $fileLabel, int $batchId): array {
    $u = $r['update'];
    $cid = (int)$u['contractId'];
    $st = $pdo->prepare('SELECT * FROM contracts WHERE id = ? FOR UPDATE');
    $st->execute([$cid]);
    $c = $st->fetch();
    if (!$c || (string)$c['officer_id'] !== $officerId || (int)$c['is_legacy'] !== 1) {
        throw new RuntimeException('CON-' . $cid . ' is not one of your imported accounts. Nothing was saved.');
    }
    $posted = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE contract_id IN (?, ?, ?) AND (payment_method IS NULL OR payment_method <> 'Imported (Excel)')");
    $posted->execute(['CON-' . $cid, (string)$cid, 'IHC-' . $cid]);
    if ((int)$posted->fetchColumn() > 0) {
        throw new RuntimeException('CON-' . $cid . ' got a payment posted in the system while you were importing. Nothing was saved — upload the file again.');
    }

    $markerIds = [];      // imported payments given an 'opening_balance' marker here
    $snapshotId = null;   // legacy_month_snapshots row written here
    $removedPays = [];    // imported payments this upload replaces (restored on undo)
    $removedAllocs = [];
    $addedPaymentId = null;
    if ($u['mode'] === 'newer') {
        $snapshotId = imp_snapshot_previous_month($pdo, $c, $officerId);
        // The new AR balance already reflects the earlier imported collections:
        // keep them as cash history but stop them reducing the new schedule.
        $alloc = $pdo->prepare(
            "INSERT IGNORE INTO payment_allocations (payment_id, contract_id, installment_kind, installment_no, allocated_amount, principal_amount)
             VALUES (?, ?, 'opening_balance', NULL, 0, 0)"
        );
        foreach (imp_imported_payments($pdo, $cid) as $p) {
            $has = $pdo->prepare('SELECT COUNT(*) FROM payment_allocations WHERE payment_id = ?');
            $has->execute([(int)$p['id']]);
            if ((int)$has->fetchColumn() === 0) { $alloc->execute([(int)$p['id'], $cid]); $markerIds[] = (int)$p['id']; }
        }
    }

    $nm = !empty($r['needsMonthly']);
    $bal = $r['openingBalance'] !== null ? max(0.0, (float)$r['openingBalance']) : 0.0;
    $email = (string)($r['email'] ?? '');
    $phone = (string)($r['phone'] ?? '');
    // Every Excel-sourced column the first import wrote is rewritten from this
    // file too (buyers code, For Collection, PDC, sales officer, financing…),
    // so the account shows the latest workbook, not a mix of old and new files.
    // The Excel code is only set when this file has one (it is a match key).
    $cut = fn($v, int $len) => ($v !== null && $v !== '') ? mb_substr((string)$v, 0, $len) : null;
    $pdo->prepare(
        'UPDATE contracts SET total_contract_price = ?, opening_balance = ?, opening_balance_as_of = ?, monthly_amortization = ?,
                installment_terms = ?, start_date = ?, needs_monthly = ?, legacy_data = ?, legacy_projection = ?,
                account_status = ?, account_remarks = ?, email = ?, cellphone_number = ?, needs_completion = ?,
                legacy_code = ?, buyer_code = ?, company = ?, branch = ?, financing_type = ?, receivable_status = ?,
                collection_type = ?, sales_officer = ?, rs_date = ?, pdc = ?, bank_name = ?, annual_interest_rate = ?,
                removed_by_batch = NULL
         WHERE id = ?'
    )->execute([
        $bal, $bal, $cutoff['asOf'], (float)$r['monthly'] <= 0.009 ? null : $r['monthly'],
        $nm ? 1 : max(1, (int)$r['terms']), $r['startDate'], $nm ? 1 : 0,
        json_encode($r['raw'], JSON_UNESCAPED_UNICODE), json_encode($r['projection'] ?: new stdClass()),
        $r['status'], $r['remarks'], $email, $phone, ($email === '' || $phone === '') ? 1 : 0,
        (string)$r['legacyCode'] !== '' ? $r['legacyCode'] : $c['legacy_code'],
        $cut($r['buyerCode'], 30), $cut($r['company'], 20), $cut($r['branch'], 60), $cut($r['financing'], 60),
        $cut($r['receivableStatus'], 60), $cut($r['collectionType'], 60), $cut($r['salesOfficer'], 100),
        $r['rsDate'], $cut($r['pdc'], 20), $r['bank'], $r['annualRate'],
        $cid,
    ]);

    if (!empty($r['accountClass']) && strtoupper((string)($c['account_class'] ?? '')) !== $r['accountClass']) {
        $pdo->prepare(
            "UPDATE contracts SET account_class = ?, account_class_source = 'import', account_class_at = NOW(), account_class_by = ?
             WHERE id = ?"
        )->execute([$r['accountClass'], $officerId, $cid]);
        imp_audit($pdo, 'account.status_set', $officerId, $officerName, [
            'contractId' => $cid, 'status' => $r['accountClass'], 'source' => 'import'
        ]);
    } elseif (empty($r['accountClass']) && (string)($c['account_class_source'] ?? '') === 'import' && (string)($c['account_class'] ?? '') !== '') {
        // A status an earlier import set (e.g. Floating for a zero AR balance)
        // follows the file: this Excel no longer implies it, so it is cleared.
        // A status set by hand or by the REMARKS upload is never touched.
        $pdo->prepare('UPDATE contracts SET account_class = NULL, account_class_source = NULL, account_class_at = NULL, account_class_by = NULL WHERE id = ?')
            ->execute([$cid]);
        imp_audit($pdo, 'account.status_set', $officerId, $officerName, [
            'contractId' => $cid, 'status' => null, 'from' => $c['account_class'], 'source' => 'import'
        ]);
    }

    $paymentAdded = false;
    if (!empty($u['paymentChanged'])) {
        $ids = array_map('intval', $u['replacePaymentIds'] ?? []);
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sp = $pdo->prepare("SELECT * FROM payments WHERE id IN ($ph) AND payment_method = 'Imported (Excel)'");
            $sp->execute($ids);
            $removedPays = $sp->fetchAll();
            $sa = $pdo->prepare("SELECT * FROM payment_allocations WHERE payment_id IN ($ph)");
            $sa->execute($ids);
            $removedAllocs = $sa->fetchAll();
            $pdo->prepare("DELETE FROM payment_allocations WHERE payment_id IN ($ph)")->execute($ids);
            $pdo->prepare("DELETE FROM payments WHERE id IN ($ph) AND payment_method = 'Imported (Excel)'")->execute($ids);
        }
        if ($r['payment']) {
            $p = $r['payment'];
            $pdo->prepare(
                'INSERT INTO payments (contract_id, amount, payment_method, date_collected, or_number, remarks, posted_by,
                                       invoice_number, installment_kind, installment_no, receipt_requested)
                 VALUES (?,?,?,?,?,?,?,?,NULL,NULL,0)'
            )->execute([
                'CON-' . $cid, $p['amount'], 'Imported (Excel)', $p['date'], $p['orNumber'],
                'Imported from the collection Excel (' . $cutoff['label'] . ' collection, updated' . ($fileLabel !== '' ? ' from ' . $fileLabel : '') . ')'
                    . ($p['orNumber'] === 'FOR OR' ? ' — OR not yet issued' : ''),
                $officerId,
                $p['orNumber'] !== 'FOR OR' ? $p['orNumber'] : null,
            ]);
            $paymentAdded = true;
            $addedPaymentId = (int)$pdo->lastInsertId();
        }
    }

    $pdo->prepare(
        'INSERT INTO import_batch_updates (batch_id, contract_id, before_json, removed_payments_json, removed_allocations_json,
                                           added_payment_id, marker_payment_ids, snapshot_id)
         VALUES (?,?,?,?,?,?,?,?)'
    )->execute([
        $batchId, $cid, json_encode($c, JSON_UNESCAPED_UNICODE),
        json_encode($removedPays, JSON_UNESCAPED_UNICODE), json_encode($removedAllocs, JSON_UNESCAPED_UNICODE),
        $addedPaymentId, json_encode($markerIds), $snapshotId,
    ]);

    return [
        'contractId' => $cid,
        'mode' => $u['mode'],
        'changes' => $u['changes'],
        'before' => ['balance' => (float)$c['opening_balance'], 'asOf' => $c['opening_balance_as_of'],
                     'monthly' => $c['monthly_amortization'] !== null ? (float)$c['monthly_amortization'] : null,
                     'startDate' => $c['start_date'], 'needsMonthly' => (int)$c['needs_monthly']],
        'after' => ['balance' => $bal, 'asOf' => $cutoff['asOf'], 'monthly' => $r['monthly'], 'startDate' => $r['startDate'], 'needsMonthly' => $nm ? 1 : 0],
        'paymentAdded' => $paymentAdded,
    ];
}

/** Re-count a batch's accounts/payments/totals after an edit. */
function imp_refresh_batch_totals(PDO $pdo, int $batchId): void {
    $st = $pdo->prepare('SELECT id, total_contract_price FROM contracts WHERE import_batch_id = ?');
    $st->execute([$batchId]);
    // Start from the file's figures for accounts that were already in the
    // system, so editing a new account never drops them from the batch totals.
    $a = $pdo->prepare('SELECT already_balance, already_collected, already_payments FROM import_batches WHERE id = ?');
    $a->execute([$batchId]);
    $a = $a->fetch() ?: [];
    $count = 0; $balance = (float)($a['already_balance'] ?? 0); $payments = (int)($a['already_payments'] ?? 0);
    $collected = (float)($a['already_collected'] ?? 0);
    foreach ($st->fetchAll() as $c) {
        $count++;
        $balance += (float)$c['total_contract_price'];
        foreach (imp_imported_payments($pdo, (int)$c['id']) as $p) { $payments++; $collected += (float)$p['amount']; }
    }
    $pdo->prepare('UPDATE import_batches SET contracts_count = ?, payments_count = ?, total_balance = ?, total_collected = ? WHERE id = ?')
        ->execute([$count, $payments, round($balance, 2), round($collected, 2), $batchId]);
}

/** Undo one import_batch_updates row: put the account back exactly as it was
 *  before that upload (columns, imported payments, allocations, month snapshot).
 *  Runs inside the caller's transaction. */
function imp_revert_update(PDO $pdo, array $u): bool {
    $cid = (int)$u['contract_id'];
    $before = json_decode((string)$u['before_json'], true);
    if (!is_array($before)) return false;
    // Payment the upload added, and its allocations.
    if (!empty($u['added_payment_id'])) {
        $pid = (int)$u['added_payment_id'];
        $pdo->prepare('DELETE FROM payment_allocations WHERE payment_id = ?')->execute([$pid]);
        $pdo->prepare("DELETE FROM payments WHERE id = ? AND payment_method = 'Imported (Excel)'")->execute([$pid]);
    }
    // 'opening_balance' markers the upload put on older imported payments.
    $markers = json_decode((string)($u['marker_payment_ids'] ?? '[]'), true) ?: [];
    if ($markers) {
        $ph = implode(',', array_fill(0, count($markers), '?'));
        $pdo->prepare("DELETE FROM payment_allocations WHERE installment_kind = 'opening_balance' AND payment_id IN ($ph)")
            ->execute(array_map('intval', $markers));
    }
    if (!empty($u['snapshot_id'])) {
        $pdo->prepare('DELETE FROM legacy_month_snapshots WHERE id = ?')->execute([(int)$u['snapshot_id']]);
    }
    // Imported payments the upload replaced come back with their original ids.
    $insertRow = function (string $table, array $row) use ($pdo): void {
        if (!$row) return;
        $cols = array_keys($row);
        $sql = 'INSERT IGNORE INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $pdo->prepare($sql)->execute(array_values($row));
    };
    foreach (json_decode((string)($u['removed_payments_json'] ?? '[]'), true) ?: [] as $p) $insertRow('payments', $p);
    foreach (json_decode((string)($u['removed_allocations_json'] ?? '[]'), true) ?: [] as $a) $insertRow('payment_allocations', $a);
    // The columns imp_apply_update() writes, back to their earlier values.
    $cols = ['total_contract_price', 'opening_balance', 'opening_balance_as_of', 'monthly_amortization', 'installment_terms',
             'start_date', 'needs_monthly', 'legacy_data', 'legacy_projection', 'account_status', 'account_remarks',
             'email', 'cellphone_number', 'needs_completion', 'legacy_code', 'buyer_code', 'company', 'branch',
             'financing_type', 'receivable_status', 'collection_type', 'sales_officer', 'rs_date', 'pdc',
             'bank_name', 'annual_interest_rate', 'removed_by_batch',
             'account_class', 'account_class_source', 'account_class_at', 'account_class_by'];
    $set = []; $vals = [];
    foreach ($cols as $col) { if (array_key_exists($col, $before)) { $set[] = $col . ' = ?'; $vals[] = $before[$col]; } }
    if (!$set) return false;
    $vals[] = $cid;
    $pdo->prepare('UPDATE contracts SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    return true;
}

/** Move an imported account to a corrected property address: release the old
 *  unit exactly as the import found it, then link/create the new one, and keep
 *  the batch's undo bookkeeping in step. Runs inside the caller's transaction. */
function imp_relink_unit(PDO $pdo, array $batch, int $contractId, string $oldLabel, string $newLabel, array $parts): void {
    $batchId = (int)$batch['id'];
    $st = $pdo->prepare('SELECT unit_ids_created, unit_links FROM import_batches WHERE id = ? FOR UPDATE');
    $st->execute([$batchId]);
    $row = $st->fetch();
    $created = array_map('intval', json_decode((string)($row['unit_ids_created'] ?? '[]'), true) ?: []);
    $links = json_decode((string)($row['unit_links'] ?? '{}'), true) ?: [];

    if ($oldLabel !== '') {
        $st = $pdo->prepare('SELECT id FROM property_units WHERE display_label = ? AND current_contract_id = ? LIMIT 1');
        $st->execute([mb_substr($oldLabel, 0, 255), $contractId]);
        $oldId = $st->fetchColumn();
        if ($oldId) {
            $oldId = (int)$oldId;
            if (in_array($oldId, $created, true)) {
                $pdo->prepare('DELETE FROM property_units WHERE id = ?')->execute([$oldId]);
                $created = array_values(array_filter($created, fn($u) => $u !== $oldId));
            } elseif (array_key_exists((string)$oldId, $links)) {
                $prev = $links[(string)$oldId];
                $pdo->prepare('UPDATE property_units SET current_contract_id = ? WHERE id = ?')->execute([$prev !== null ? (int)$prev : null, $oldId]);
                unset($links[(string)$oldId]);
            }
        }
    }

    if ($newLabel !== '') {
        $label = mb_substr($newLabel, 0, 255);
        $st = $pdo->prepare('SELECT id, current_contract_id FROM property_units WHERE display_label = ? LIMIT 1');
        $st->execute([$label]);
        $unit = $st->fetch();
        if ($unit) {
            $uid = (int)$unit['id'];
            if (!in_array($uid, $created, true) && !array_key_exists((string)$uid, $links)) {
                $links[(string)$uid] = $unit['current_contract_id'] !== null ? (int)$unit['current_contract_id'] : null;
            }
            $pdo->prepare('UPDATE property_units SET current_contract_id = ? WHERE id = ?')->execute([$contractId, $uid]);
        } else {
            $pdo->prepare(
                "INSERT INTO property_units (display_label, project, phase, building, unit_number, status, current_contract_id)
                 VALUES (?,?,?,?,?, 'SOLD', ?)"
            )->execute([
                $label,
                $parts['project'] !== '' ? mb_substr($parts['project'], 0, 255) : null,
                $parts['phase'] !== '' ? mb_substr($parts['phase'], 0, 120) : null,
                $parts['block'] !== '' ? mb_substr($parts['block'], 0, 255) : null,
                $parts['lot'] !== '' ? mb_substr($parts['lot'], 0, 100) : null,
                $contractId,
            ]);
            $created[] = (int)$pdo->lastInsertId();
        }
    }

    $pdo->prepare('UPDATE import_batches SET unit_ids_created = ?, unit_links = ? WHERE id = ?')
        ->execute([json_encode($created), json_encode((object)$links), $batchId]);
}

/** What the Review table shows/edits for one imported contract. */
function imp_account_view(PDO $pdo, array $c): array {
    $cid = (int)$c['id'];
    $imported = imp_imported_payments($pdo, $cid);
    $schedulePayments = [];
    $st = $pdo->prepare('SELECT amount, date_collected, payment_method FROM payments WHERE contract_id IN (?, ?, ?) ORDER BY date_collected, id');
    $st->execute(['CON-' . $cid, (string)$cid, 'IHC-' . $cid]);
    foreach ($st->fetchAll() as $p) $schedulePayments[] = ['amount' => (float)$p['amount'], 'date' => (string)$p['date_collected'], 'method' => $p['payment_method'] !== null ? (string)$p['payment_method'] : null];
    $sched = ihc_schedule($c, $schedulePayments);
    $next = $sched['next'];
    $first = $imported[0] ?? null;
    return [
        'contractId' => $cid,
        'legacyCode' => $c['legacy_code'],
        'clientName' => (string)$c['client_name'],
        'project' => (string)($c['project_name'] ?? ''),
        'phase' => (string)($c['project_phase'] ?? ''),
        'block' => (string)($c['block_no'] ?? ''),
        'lot' => (string)($c['lot_no'] ?? ''),
        'propertyAddress' => (string)($c['property_address'] ?? ''),
        'balance' => (float)$c['total_contract_price'],
        'monthly' => (float)($c['monthly_amortization'] ?? 0),
        'terms' => (int)$c['installment_terms'],
        'firstDue' => ihc_add_months((string)$c['start_date'], 1),
        'email' => (string)$c['email'],
        'phone' => (string)$c['cellphone_number'],
        'accountStatus' => $c['account_status'],
        'needsMonthly' => !empty($c['needs_monthly']),
        'accountClass' => $c['account_class'] ?? null,
        'payment' => $first ? [
            'amount' => (float)$first['amount'],
            'date' => (string)$first['date_collected'],
            'orNumber' => (string)$first['or_number'],
        ] : null,
        'outstanding' => (float)$sched['outstanding'],
        'nextDue' => $next ? (string)$next['dueDate'] : null,
        'nextAmount' => $next ? (float)$next['amount'] : 0.0,
    ];
}

function imp_audit(PDO $pdo, string $action, string $actorId, string $actorName, array $details): void {
    try {
        $pdo->prepare(
            'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([$action, null, null, null, $actorId, $actorName, json_encode($details)]);
    } catch (Throwable $e) { /* audit is best-effort */ }
}

try {
    $pdo = ihc_pdo();
    ihc_ensure_officer_code($pdo);
    ihc_ensure_legacy_contract_columns($pdo);
    ihc_ensure_account_class($pdo);
    ihc_ensure_import_batches($pdo);

    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 40 * 1024 * 1024) imp_fail('The upload is too large.');
    $data = json_decode($raw, true);
    if (!is_array($data)) imp_fail('Invalid JSON request.');

    $action = (string)($data['action'] ?? '');
    $officer = imp_officer($pdo, trim((string)($data['officerId'] ?? '')));
    $officerId = (string)$officer['id'];

    if ($action === 'incomplete') {
        $st = $pdo->prepare(
            "SELECT id, client_name, property_address, email, cellphone_number, legacy_code
             FROM contracts WHERE officer_id = ? AND needs_completion = 1 ORDER BY client_name"
        );
        $st->execute([$officerId]);
        $list = array_map(fn($r) => [
            'contractId' => (int)$r['id'],
            'clientName' => (string)$r['client_name'],
            'propertyAddress' => (string)($r['property_address'] ?? ''),
            'email' => (string)$r['email'],
            'phone' => (string)$r['cellphone_number'],
            'legacyCode' => $r['legacy_code'],
        ], $st->fetchAll());
        echo json_encode(['success' => true, 'accounts' => $list]);
        exit;
    }

    if ($action === 'complete_contact') {
        $contractId = (int)($data['contractId'] ?? 0);
        $st = $pdo->prepare('SELECT id, officer_id FROM contracts WHERE id = ? LIMIT 1');
        $st->execute([$contractId]);
        $row = $st->fetch();
        if (!$row || trim((string)$row['officer_id']) !== $officerId) imp_fail('Contract not found among your accounts.', 404);
        $email = strtolower(trim((string)($data['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) imp_fail('Please enter a valid email address.');
        $phone = imp_phone((string)($data['phone'] ?? ''));
        if ($phone === null) imp_fail('Cellphone number must be an 11-digit mobile number (09XXXXXXXXX).');
        $needs = ($email === '' || $phone === '') ? 1 : 0;
        $pdo->prepare('UPDATE contracts SET email = ?, cellphone_number = ?, needs_completion = ? WHERE id = ?')
            ->execute([$email, $phone, $needs, $contractId]);
        echo json_encode(['success' => true, 'needsCompletion' => (bool)$needs, 'phone' => $phone, 'email' => $email]);
        exit;
    }

    // ---- Import batches: review / edit / undo / confirm ----------------
    if ($action === 'batches') {
        $st = $pdo->prepare("SELECT * FROM import_batches WHERE officer_id = ? AND status <> 'UNDONE' ORDER BY id DESC");
        $st->execute([$officerId]);
        // Accounts still flagged needs_monthly — the clerk needs to see which
        // batch holds them (they stay editable even after the batch is confirmed).
        $needSt = $pdo->prepare('SELECT import_batch_id, COUNT(*) n FROM contracts WHERE officer_id = ? AND needs_monthly = 1 AND import_batch_id IS NOT NULL GROUP BY import_batch_id');
        $needSt->execute([$officerId]);
        $needsByBatch = [];
        foreach ($needSt->fetchAll() as $r) $needsByBatch[(int)$r['import_batch_id']] = (int)$r['n'];
        $list = array_map(fn($b) => [
            'batchId' => (int)$b['id'],
            'status' => (string)$b['status'],
            'fileName' => $b['file_name'],
            'cutoffLabel' => $b['cutoff_label'],
            'contracts' => (int)$b['contracts_count'],
            'payments' => (int)$b['payments_count'],
            'totalBalance' => (float)$b['total_balance'],
            'totalCollected' => (float)$b['total_collected'],
            'createdAt' => (string)$b['created_at'],
            'confirmedAt' => $b['confirmed_at'],
            'fileRows' => $b['file_rows'] !== null ? (int)$b['file_rows'] : null,
            'alreadyRows' => (int)($b['already_rows'] ?? 0),
            'updated' => (int)($b['updated_count'] ?? 0),
            'removed' => (int)($b['removed_count'] ?? 0),
            'needsMonthly' => $needsByBatch[(int)$b['id']] ?? 0,
            'skipped' => $b['skipped_rows'] !== null ? (json_decode((string)$b['skipped_rows'], true) ?: []) : null,
        ], $st->fetchAll());
        echo json_encode(['success' => true, 'batches' => $list]);
        exit;
    }

    if ($action === 'batch_accounts') {
        $batch = imp_batch($pdo, (int)($data['batchId'] ?? 0), $officerId);
        $st = $pdo->prepare('SELECT * FROM contracts WHERE import_batch_id = ? ORDER BY client_name, id');
        $st->execute([(int)$batch['id']]);
        $accounts = array_map(fn($c) => imp_account_view($pdo, $c), $st->fetchAll());
        echo json_encode(['success' => true, 'batch' => ['batchId' => (int)$batch['id'], 'status' => $batch['status']], 'accounts' => $accounts]);
        exit;
    }

    if ($action === 'update_account') {
        $contractId = (int)($data['contractId'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM contracts WHERE id = ? LIMIT 1');
        $st->execute([$contractId]);
        $c = $st->fetch();
        if (!$c || trim((string)$c['officer_id']) !== $officerId || empty($c['import_batch_id'])) imp_fail('Imported account not found among your accounts.', 404);
        $batch = imp_batch($pdo, (int)$c['import_batch_id'], $officerId);
        // "Needs monthly" accounts stay editable after confirmation — that is
        // how the clerk completes them.
        if ($batch['status'] !== 'FOR_VERIFICATION' && empty($c['needs_monthly'])) imp_fail('This batch is already confirmed and can no longer be edited here.', 409);

        $f = is_array($data['fields'] ?? null) ? $data['fields'] : [];
        $name = trim(preg_replace('/\s+/', ' ', (string)($f['clientName'] ?? $c['client_name'])));
        $project = trim((string)($f['project'] ?? $c['project_name']));
        $phase = trim((string)($f['phase'] ?? $c['project_phase']));
        $blk = trim((string)($f['block'] ?? $c['block_no']));
        $lot = trim((string)($f['lot'] ?? $c['lot_no']));
        $balance = imp_num($f['balance'] ?? $c['total_contract_price']);
        $monthly = imp_num($f['monthly'] ?? $c['monthly_amortization']);
        $firstDue = imp_date($f['firstDue'] ?? ihc_add_months((string)$c['start_date'], 1));
        $email = strtolower(trim((string)($f['email'] ?? $c['email'])));
        $phone = imp_phone((string)($f['phone'] ?? $c['cellphone_number']));

        if ($name === '') imp_fail('Buyer name is required.');
        if ($balance === null || $balance <= 0) imp_fail('Balance must be more than zero.');
        if ($monthly === null || $monthly <= 0) imp_fail('Monthly amount must be more than zero.');
        if ($monthly > $balance + 0.009) $monthly = $balance;
        if (!$firstDue) imp_fail('First due date is not a valid date.');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) imp_fail('Please enter a valid email address.');
        if ($phone === null) imp_fail('Cellphone number must be an 11-digit mobile number (09XXXXXXXXX).');
        $balance = round($balance, 2); $monthly = round($monthly, 2);
        $terms = max(1, (int)ceil(round($balance / $monthly, 6)));
        [$fy, $fm, $fd] = array_map('intval', explode('-', $firstDue));
        $startDate = imp_ymd($fy, $fm - 1, $fd);

        $pay = is_array($f['payment'] ?? null) ? $f['payment'] : null;
        if ($pay !== null) {
            $payAmount = imp_num($pay['amount'] ?? 0) ?? 0.0;
            if ($payAmount < 0) imp_fail('Collected amount cannot be negative.');
            if ($payAmount > $balance + 0.009) imp_fail('Collected amount is larger than the balance.');
            $payDate = $payAmount > 0 ? imp_date($pay['date'] ?? '') : null;
            if ($payAmount > 0 && !$payDate) imp_fail('Enter the date of the collected payment.');
            $payOr = mb_substr(trim((string)($pay['orNumber'] ?? '')), 0, 100);
            if ($payOr === '') $payOr = 'FOR OR';
        }

        $newAddress = imp_property_address($blk, $lot, $phase, $project);
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE contracts SET client_name = ?, project_name = ?, project_phase = ?, block_no = ?, lot_no = ?,
                        property_address = ?, total_contract_price = ?, opening_balance = ?, monthly_amortization = ?,
                        installment_terms = ?, start_date = ?, email = ?, cellphone_number = ?, needs_completion = ?,
                        needs_monthly = 0
                 WHERE id = ?'
            )->execute([
                mb_substr($name, 0, 255),
                $project !== '' ? mb_substr($project, 0, 255) : null,
                $phase !== '' ? mb_substr($phase, 0, 120) : null,
                $blk !== '' ? mb_substr($blk, 0, 50) : null,
                $lot !== '' ? mb_substr($lot, 0, 50) : null,
                $newAddress !== '' ? $newAddress : null,
                $balance, $balance, $monthly, $terms, $startDate,
                $email, $phone, ($email === '' || $phone === '') ? 1 : 0,
                $contractId,
            ]);

            if ($newAddress !== (string)($c['property_address'] ?? '')) {
                imp_relink_unit($pdo, $batch, $contractId, (string)($c['property_address'] ?? ''), $newAddress,
                    ['project' => $project, 'phase' => $phase, 'block' => $blk, 'lot' => $lot]);
            }

            if ($pay !== null) {
                $existing = imp_imported_payments($pdo, $contractId);
                if ($payAmount <= 0.009) {
                    foreach ($existing as $p) $pdo->prepare('DELETE FROM payments WHERE id = ?')->execute([(int)$p['id']]);
                } elseif ($existing) {
                    $pdo->prepare('UPDATE payments SET amount = ?, date_collected = ?, or_number = ?, invoice_number = ? WHERE id = ?')
                        ->execute([round($payAmount, 2), $payDate, $payOr, $payOr !== 'FOR OR' ? $payOr : null, (int)$existing[0]['id']]);
                    for ($i = 1; $i < count($existing); $i++) $pdo->prepare('DELETE FROM payments WHERE id = ?')->execute([(int)$existing[$i]['id']]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO payments (contract_id, amount, payment_method, date_collected, or_number, remarks, posted_by,
                                               invoice_number, installment_kind, installment_no, receipt_requested)
                         VALUES (?,?,?,?,?,?,?,?,NULL,NULL,0)'
                    )->execute([
                        'CON-' . $contractId, round($payAmount, 2), 'Imported (Excel)', $payDate, $payOr,
                        'Imported from the collection Excel (' . $batch['cutoff_label'] . ' collection)' . ($payOr === 'FOR OR' ? ' — OR not yet issued' : ''),
                        $officerId, $payOr !== 'FOR OR' ? $payOr : null,
                    ]);
                }
            }

            imp_refresh_batch_totals($pdo, (int)$batch['id']);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) imp_fail('Another unit already uses that address.', 409);
            throw $e;
        }

        $st = $pdo->prepare('SELECT * FROM contracts WHERE id = ? LIMIT 1');
        $st->execute([$contractId]);
        echo json_encode(['success' => true, 'message' => 'Account updated.', 'account' => imp_account_view($pdo, $st->fetch())]);
        exit;
    }

    if ($action === 'undo_batch') {
        $batch = imp_batch($pdo, (int)($data['batchId'] ?? 0), $officerId);
        if ($batch['status'] !== 'FOR_VERIFICATION') imp_fail('Only batches still "For Verification" can be undone.', 409);
        $batchId = (int)$batch['id'];
        $ids = array_map('intval', $pdo->query('SELECT id FROM contracts WHERE import_batch_id = ' . $batchId)->fetchAll(PDO::FETCH_COLUMN));
        // Existing accounts this batch updated (restored, never deleted).
        $updSt = $pdo->prepare('SELECT * FROM import_batch_updates WHERE batch_id = ? ORDER BY id DESC');
        $updSt->execute([$batchId]);
        $updates = $updSt->fetchAll();
        $updIds = array_values(array_unique(array_map(fn($u) => (int)$u['contract_id'], $updates)));

        // A LATER upload that changed these accounts must be undone first,
        // otherwise this undo would wipe or rewind that batch's work.
        $touched = array_values(array_unique(array_merge($ids, $updIds)));
        if ($touched) {
            $ph = implode(',', array_fill(0, count($touched), '?'));
            $later = $pdo->prepare("SELECT DISTINCT u.batch_id FROM import_batch_updates u JOIN import_batches b ON b.id = u.batch_id
                                    WHERE u.contract_id IN ($ph) AND u.batch_id > ? AND b.status <> 'UNDONE' ORDER BY u.batch_id");
            $later->execute(array_merge($touched, [$batchId]));
            $laterIds = array_map('intval', $later->fetchAll(PDO::FETCH_COLUMN));
            if ($laterIds) {
                imp_fail('Cannot undo batch #' . $batchId . ': batch #' . implode(', #', $laterIds) . ' later updated some of the same accounts. Undo the newer batch first.', 409);
            }
        }

        // Anything recorded in the system after the import would be lost.
        $blocking = imp_post_import_activity($pdo, $touched);
        if ($blocking) {
            imp_fail('Cannot undo: ' . implode('; ', $blocking) . ' was recorded in the system for these accounts after the import. Edit the affected accounts instead.', 409);
        }

        $created = json_decode((string)($batch['unit_ids_created'] ?? '[]'), true) ?: [];
        $links = json_decode((string)($batch['unit_links'] ?? '{}'), true) ?: [];
        $pdo->beginTransaction();
        try {
            // 1) Rewind the existing accounts this batch updated (newest first).
            $restored = 0;
            foreach ($updates as $u) imp_revert_update($pdo, $u) && $restored++;

            // 2) Remove the accounts this batch created.
            $removedPayments = 0;
            foreach ($ids as $cid) {
                foreach (imp_imported_payments($pdo, $cid) as $p) {
                    $pdo->prepare('DELETE FROM payments WHERE id = ?')->execute([(int)$p['id']]);
                    $removedPayments++;
                }
            }
            if ($ids) {
                $in = implode(',', $ids);
                foreach ($links as $uid => $prev) {
                    $pdo->prepare("UPDATE property_units SET current_contract_id = ? WHERE id = ? AND current_contract_id IN ($in)")
                        ->execute([$prev !== null ? (int)$prev : null, (int)$uid]);
                }
                foreach ($created as $uid) {
                    $pdo->prepare("DELETE FROM property_units WHERE id = ? AND (current_contract_id IS NULL OR current_contract_id IN ($in))")
                        ->execute([(int)$uid]);
                }
                $pdo->exec('DELETE FROM contracts WHERE import_batch_id = ' . $batchId);
            }
            $pdo->prepare("UPDATE import_batches SET status = 'UNDONE', undone_at = NOW() WHERE id = ?")->execute([$batchId]);
            imp_audit($pdo, 'contracts.import_undone', $officerId, (string)$officer['full_name'],
                ['batchId' => $batchId, 'contracts' => count($ids), 'payments' => $removedPayments, 'restored' => $restored]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        echo json_encode(['success' => true, 'message' => 'Batch #' . $batchId . ' undone — ' . count($ids) . ' new account(s) removed'
            . ($restored ? ', ' . $restored . ' existing account(s) restored to how they were before this upload' : '') . '.']);
        exit;
    }

    if ($action === 'confirm_batch') {
        $batch = imp_batch($pdo, (int)($data['batchId'] ?? 0), $officerId);
        if ($batch['status'] !== 'FOR_VERIFICATION') imp_fail('This batch is not waiting for verification.', 409);
        $pdo->prepare("UPDATE import_batches SET status = 'CONFIRMED', confirmed_at = NOW() WHERE id = ?")->execute([(int)$batch['id']]);
        imp_audit($pdo, 'contracts.import_confirmed', $officerId, (string)$officer['full_name'],
            ['batchId' => (int)$batch['id'], 'contracts' => (int)$batch['contracts_count']]);
        echo json_encode(['success' => true, 'message' => 'Batch #' . $batch['id'] . ' confirmed. Its accounts are now final and reminders are enabled.']);
        exit;
    }

    if (!in_array($action, ['preview', 'commit', 'month_snapshot'], true)) imp_fail('Unknown action.');

    $headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];
    $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
    if (!$headers || !$rows) imp_fail('No rows found in the file.');
    if (count($rows) > IMP_MAX_ROWS) imp_fail('Too many rows (max ' . IMP_MAX_ROWS . ' per upload).');

    $overrides = is_array($data['overrides'] ?? null) ? $data['overrides'] : [];
    $result = imp_analyze($pdo, $officer, $headers, $rows, $overrides);

    // ---- Month history (reporting only) ----------------------------------
    // POST {action:'month_snapshot', officerId, headers, rows:[{n,cells}], fileName}
    // Saves this clerk's rows of an OLDER workbook month (its "AR Balance as of
    // <Month> <Year>" block: actual due, arrears, collected, payment date) into
    // legacy_month_snapshots, replacing that clerk's earlier rows for the
    // month. Balances and schedules are untouched; Dues uses it for that month.
    if ($action === 'month_snapshot') {
        ihc_ensure_month_snapshots($pdo);
        $code = strtoupper(trim((string)($officer['officer_code'] ?? '')));
        if ($code === '') imp_fail('This clerk has no Officer Code yet.');
        $headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];
        $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
        $H = array_map('imp_norm_header', $headers);
        $find = function (string $name, int $after = -1) use ($H): ?int {
            foreach ($H as $i => $h) if ($i > $after && $h === $name) return $i;
            return null;
        };
        $arIdx = null; $y = 0; $mo = 0;
        foreach ($H as $i => $h) {
            if (preg_match('/^AR BALANCE AS OF ([A-Z]+)\.? (\d{4})$/', $h, $m) && ($mon = IMP_MONTHS[substr($m[1], 0, 3)] ?? 0)) {
                $arIdx = $i; $y = (int)$m[2]; $mo = $mon; break; // the workbook's own month
            }
        }
        if ($arIdx === null) imp_fail('Could not find an "AR Balance as of <Month> <Year>" column.');
        $month = sprintf('%04d-%02d', $y, $mo);
        $col = [
            'due' => null, 'arrears' => null, 'total' => null, 'collected' => null, 'payDate' => null,
            'officer' => $find('COLLECTION OFFICER'), 'code' => $find('AJ CODE'), 'project' => $find('PROJECT'),
            'phase' => $find('PHASE'), 'blk' => $find('BLK'), 'lot' => $find('LOT'), 'dueDay' => $find('DUE DATE'),
            'status' => $find('STATUS'), 'name' => null,
        ];
        foreach ($H as $i => $h) {
            if ($col['name'] === null && strpos($h, 'BUYER') === 0 && strpos($h, 'NAME') !== false) $col['name'] = $i;
            if ($i <= $arIdx) continue;
            if ($col['due'] === null && strpos($h, 'ACTUAL DUE') === 0) $col['due'] = $i;
            if ($col['arrears'] === null && $h === 'ARREARS') $col['arrears'] = $i;
            if ($col['total'] === null && strpos($h, 'TOTAL DUE') === 0) $col['total'] = $i;
            if ($col['collected'] === null && $h === 'AMOUNT COLLECTED') $col['collected'] = $i;
            if ($col['payDate'] === null && $h === 'DATE OF PAYMENT') $col['payDate'] = $i;
        }
        if ($col['name'] === null || $col['due'] === null || $col['officer'] === null) imp_fail('The workbook is missing the buyer, actual due or collection officer column.');

        // This clerk's imported contracts, matched like the import does.
        $byCode = []; $byKey = [];
        $st = $pdo->prepare('SELECT id, client_name, property_address, legacy_code FROM contracts WHERE officer_id = ? AND is_legacy = 1');
        $st->execute([$officerId]);
        foreach ($st->fetchAll() as $e) {
            if (trim((string)$e['legacy_code']) !== '') $byCode[strtoupper(trim((string)$e['legacy_code']))] = (int)$e['id'];
            $byKey[imp_key((string)$e['client_name'], (string)$e['property_address'])] = (int)$e['id'];
        }
        $cell = fn($cells, $i) => $i === null ? null : ($cells[$i] ?? null);
        $first = $month . '-01'; $last = date('Y-m-t', strtotime($first));
        $out = []; $tot = ['due' => 0, 'arrears' => 0, 'total' => 0, 'collected' => 0, 'ar' => 0]; $matched = 0;
        foreach ($rows as $row) {
            $cells = is_array($row['cells'] ?? null) ? $row['cells'] : [];
            if (strtoupper(imp_str($cell($cells, $col['officer']))) !== $code) continue;
            $name = imp_str($cell($cells, $col['name'])); if ($name === '') continue;
            $blk = imp_str($cell($cells, $col['blk'])); $lot = imp_str($cell($cells, $col['lot']));
            $address = imp_property_address($blk, $lot, imp_str($cell($cells, $col['phase'])), imp_str($cell($cells, $col['project'])));
            $lc = strtoupper(imp_str($cell($cells, $col['code'])));
            $cid = ($lc !== '' && isset($byCode[$lc])) ? $byCode[$lc] : ($byKey[imp_key($name, $address)] ?? null);
            if ($cid) $matched++;
            $dueDay = (int)imp_num($cell($cells, $col['dueDay']));
            $dueDate = imp_ymd($y, $mo, $dueDay > 0 ? $dueDay : 1);
            $collected = (float)imp_num($cell($cells, $col['collected']));
            $payDate = null;
            if ($collected > 0) {
                $dates = array_filter(array_map('imp_date', preg_split('/\s*,\s*/', imp_str($cell($cells, $col['payDate'])))));
                $payDate = $dates ? end($dates) : $dueDate;
                if ($payDate < $first || $payDate > $last) $payDate = $payDate < $first ? $first : $last; // listed as this month's collection
            }
            $r = [
                'contract' => $cid, 'code' => $lc ?: null, 'name' => mb_substr($name, 0, 255), 'property' => $address,
                'status' => mb_substr(imp_str($cell($cells, $col['status'])), 0, 100) ?: null,
                'ar' => (float)imp_num($cell($cells, $arIdx)),
                'due' => (float)imp_num($cell($cells, $col['due'])),
                'arrears' => (float)imp_num($cell($cells, $col['arrears'])),
                'total' => $col['total'] === null ? null : (float)imp_num($cell($cells, $col['total'])),
                'collected' => $collected, 'dueDate' => $dueDate, 'payDate' => $payDate, 'n' => (int)($row['n'] ?? 0),
            ];
            foreach (['due', 'arrears', 'total', 'collected', 'ar'] as $f) $tot[$f] += (float)$r[$f];
            $out[] = $r;
        }
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM legacy_month_snapshots WHERE officer_id = ? AND month = ?')->execute([$officerId, $month]);
        $ins = $pdo->prepare('INSERT INTO legacy_month_snapshots (officer_id, month, contract_id, legacy_code, client_name, property, account_status, ar_balance, actual_due, arrears, total_due, collected, due_date, pay_date, source_file, row_no) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($out as $r) {
            $ins->execute([$officerId, $month, $r['contract'], $r['code'], $r['name'], $r['property'], $r['status'], $r['ar'], $r['due'], $r['arrears'], $r['total'], $r['collected'], $r['dueDate'], $r['payDate'], mb_substr((string)($data['fileName'] ?? ''), 0, 255), $r['n']]);
        }
        $pdo->commit();
        echo json_encode(['success' => true, 'month' => $month, 'rows' => count($out), 'matchedContracts' => $matched,
            'totals' => array_map(fn($v) => round($v, 2), $tot)]);
        exit;
    }

    if ($action === 'preview') {
        $summary = ['ok' => 0, 'warn' => 0, 'error' => 0];
        foreach ($result['rows'] as $r) $summary[$r['level']]++;
        // The raw row is only needed at commit time.
        $rowsOut = array_map(function ($r) { unset($r['raw']); return $r; }, $result['rows']);
        echo json_encode([
            'success' => true,
            'officer' => ['id' => $officerId, 'name' => $officer['full_name'], 'code' => $officer['officer_code']],
            'cutoff' => $result['cutoff'],
            'summary' => $summary,
            'otherOfficers' => $result['otherOfficers'],
            'missing' => $result['missing'],
            'rows' => $rowsOut,
        ]);
        exit;
    }

    // ---- commit ----
    $toImport = [];
    $problems = [];
    $skipped = []; // this clerk's rows that will NOT be imported, with the reason
    $alreadyIn = 0; // this clerk's rows that were imported earlier
    $alreadyBal = 0.0; $alreadyCol = 0.0; $alreadyPays = 0; // their figures in THIS file
    $toUpdate = []; // of those, the ones this file changes (Excel wins)
    foreach ($result['rows'] as $r) {
        $ov = is_array($overrides[(string)$r['n']] ?? null) ? $overrides[(string)$r['n']] : [];
        $include = array_key_exists('include', $ov) ? (bool)$ov['include'] : $r['level'] !== 'error';
        // Rows already in the system are not "missing": update them when the
        // file changed something, otherwise just count them.
        if ($r['existingContractId']) {
            // Except an ERROR row (same account under another clerk, a newer
            // balance, payments posted since): it is not imported and used to
            // be dropped silently, so its Excel figures vanished from the
            // totals with no "not imported — see why" entry to explain the gap.
            if ($r['level'] === 'error') {
                $skipped[] = [
                    'n' => $r['n'],
                    'legacyCode' => $r['legacyCode'],
                    'clientName' => $r['clientName'],
                    'propertyAddress' => $r['propertyAddress'],
                    'status' => $r['status'],
                    'balance' => $r['openingBalance'],
                    'reason' => implode(' ', $r['errors']),
                ];
                continue;
            }
            $alreadyIn++;
            $alreadyBal += (float)($r['openingBalance'] ?? 0);
            if (!empty($r['payment'])) { $alreadyCol += (float)$r['payment']['amount']; $alreadyPays++; }
            if ($include && $r['level'] !== 'error' && !empty($r['update']) && empty($r['update']['unchanged'])) {
                $ct = imp_contact($ov, $r);
                $r['email'] = $ct['email'];
                $r['phone'] = $ct['phone'];
                $toUpdate[] = $r;
            }
            continue;
        }
        if (!$include || $r['level'] === 'error') {
            $skipped[] = [
                'n' => $r['n'],
                'legacyCode' => $r['legacyCode'],
                'clientName' => $r['clientName'],
                'propertyAddress' => $r['propertyAddress'],
                'status' => $r['status'],
                'balance' => $r['openingBalance'],
                'reason' => $r['level'] === 'error' ? implode(' ', $r['errors']) : 'Unchecked by you in the preview.',
            ];
        }
        if (!$include) continue;
        if ($r['level'] === 'error') { $problems[] = 'Row ' . $r['n'] . ': ' . implode(' ', $r['errors']); continue; }
        $ct = imp_contact($ov, $r);
        $r['email'] = $ct['email'];
        $r['phone'] = $ct['phone'];
        $toImport[] = $r;
    }
    if ($problems) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Fix these rows first: ' . implode(' | ', array_slice($problems, 0, 8)) . (count($problems) > 8 ? ' …' : ''), 'problems' => $problems]);
        exit;
    }
    // Accounts the file no longer lists that the clerk ticked to take out —
    // only ids the analysis itself found missing are honoured.
    $missingById = [];
    foreach ($result['missing'] as $m) $missingById[(int)$m['contractId']] = $m;
    $toRemove = [];
    foreach ((array)($data['removeMissing'] ?? []) as $id) {
        $id = (int)$id;
        if (isset($missingById[$id])) $toRemove[$id] = $missingById[$id];
    }
    $toRemove = array_values($toRemove);
    if (!$toImport && !$toUpdate && !$toRemove) imp_fail('No rows selected — every account in this file is already in the system with the same figures.');
    if (($data['reconciled'] ?? false) !== true) {
        imp_fail('Check the totals against your Excel and tick "These totals match my Excel" before importing.');
    }

    $asOf = $result['cutoff']['asOf'];
    $now = date('Y-m-d H:i:s');
    $imported = 0; $paymentsAdded = 0; $incomplete = 0; $unitsCreated = 0;
    $totalBalance = 0.0; $totalCollected = 0.0;
    $createdUnitIds = [];   // units this batch inserted (deleted on undo)
    $unitLinks = [];        // existing unit id => its previous current_contract_id (restored on undo)
    $fileName = mb_substr(trim((string)($data['fileName'] ?? '')), 0, 255);

    $insContract = $pdo->prepare(
        'INSERT INTO contracts
            (client_name, email, cellphone_number, total_contract_price, downpayment, installment_terms, start_date,
             property_address, officer_id, dp_mode, dp_terms, bank_name, annual_interest_rate, discount_amount,
             project_name, project_phase, block_no, lot_no,
             is_legacy, needs_completion, legacy_code, buyer_code, company, branch, financing_type, receivable_status,
             collection_type, sales_officer, rs_date, pdc, account_status, account_remarks, monthly_amortization,
             opening_balance, opening_balance_as_of, legacy_data, imported_at, imported_by, import_batch_id,
             needs_monthly, legacy_projection)
         VALUES (?,?,?,?,0,?,?, ?,?,\'lump\',NULL,?,?,0, ?,?,?,?, 1,?,?,?,?,?,?,?, ?,?,?,?,?,?,?, ?,?,?,?,?,?, ?,?)'
    );
    $findUnit = $pdo->prepare('SELECT id, current_contract_id FROM property_units WHERE display_label = ? LIMIT 1');
    $linkUnit = $pdo->prepare('UPDATE property_units SET current_contract_id = ? WHERE id = ?');
    $insUnit = $pdo->prepare(
        "INSERT INTO property_units (display_label, project, phase, building, unit_number, status, current_contract_id)
         VALUES (?,?,?,?,?, 'SOLD', ?)"
    );
    $insPayment = $pdo->prepare(
        'INSERT INTO payments (contract_id, amount, payment_method, date_collected, or_number, remarks, posted_by,
                               invoice_number, installment_kind, installment_no, receipt_requested)
         VALUES (?,?,?,?,?,?,?,?,NULL,NULL,0)'
    );

    // DDL commits implicitly in MySQL, so self-heal tables before the transaction.
    if ($toUpdate) ihc_ensure_month_snapshots($pdo);

    $pdo->beginTransaction();
    try {
        // Every upload is its OWN batch — also when the file only updates
        // accounts that are already in the system — so it has a history row,
        // its own figures, and an Undo that touches only what it did.
        $pdo->prepare(
            "INSERT INTO import_batches (officer_id, status, file_name, cutoff_label, as_of)
             VALUES (?, 'FOR_VERIFICATION', ?, ?, ?)"
        )->execute([$officerId, $fileName !== '' ? $fileName : null, $result['cutoff']['label'], $asOf]);
        $batchId = (int)$pdo->lastInsertId();

        // Existing accounts: updated in place (Excel wins) and recorded under
        // THIS batch. Their file figures are added to the batch totals below.
        $updated = []; $updatePayments = 0;
        foreach ($toUpdate as $r) {
            $res = imp_apply_update($pdo, $r, $result['cutoff'], $officerId, (string)$officer['full_name'], $fileName, $batchId);
            $updated[] = $res;
            if ($res['paymentAdded']) $updatePayments++;
        }

        // Accounts this file no longer lists (ticked by the clerk): KEPT, but
        // marked as taken out by THIS batch so the dashboards and reports stop
        // counting them. The before-row goes into import_batch_updates, so
        // undoing this batch brings them back and a later-batch check covers them.
        $removed = [];
        foreach ($toRemove as $m) {
            $cid = (int)$m['contractId'];
            $st = $pdo->prepare('SELECT * FROM contracts WHERE id = ? FOR UPDATE');
            $st->execute([$cid]);
            $c = $st->fetch();
            if (!$c || (string)$c['officer_id'] !== $officerId || (int)$c['is_legacy'] !== 1 || ihc_is_removed_contract($c)) continue;
            $pdo->prepare(
                'INSERT INTO import_batch_updates (batch_id, contract_id, before_json, removed_payments_json, removed_allocations_json,
                                                   added_payment_id, marker_payment_ids, snapshot_id)
                 VALUES (?,?,?,?,?,?,?,?)'
            )->execute([$batchId, $cid, json_encode($c, JSON_UNESCAPED_UNICODE), '[]', '[]', null, '[]', null]);
            $pdo->prepare('UPDATE contracts SET removed_by_batch = ? WHERE id = ?')->execute([$batchId, $cid]);
            $removed[] = ['contractId' => $cid, 'clientName' => $c['client_name'], 'property' => $c['property_address'],
                          'balance' => $c['opening_balance'] !== null ? (float)$c['opening_balance'] : null];
        }
        if ($removed) {
            try {
                $pdo->prepare(
                    'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
                     VALUES (?,?,?,?,?,?,?)'
                )->execute(['contracts.import_removed', null, null, null, $officerId, (string)$officer['full_name'],
                    json_encode(['batchId' => $batchId, 'cutoff' => $result['cutoff']['label'], 'file' => $fileName, 'accounts' => $removed], JSON_UNESCAPED_UNICODE)]);
            } catch (Throwable $e) { /* audit is best-effort */ }
        }
        if ($updated) {
            try {
                $pdo->prepare(
                    'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
                     VALUES (?,?,?,?,?,?,?)'
                )->execute(['contracts.import_updated', null, null, null, $officerId, (string)$officer['full_name'],
                    json_encode(['batchId' => $batchId, 'cutoff' => $result['cutoff']['label'], 'file' => $fileName, 'accounts' => $updated], JSON_UNESCAPED_UNICODE)]);
            } catch (Throwable $e) { /* audit is best-effort */ }
        }

        foreach ($toImport as $r) {
            $needs = ($r['email'] === '' || $r['phone'] === '') ? 1 : 0;
            $nm = !empty($r['needsMonthly']);
            $balanceIn = $r['openingBalance'] !== null ? max(0.0, (float)$r['openingBalance']) : 0.0;
            $insContract->execute([
                $r['clientName'], $r['email'], $r['phone'], $balanceIn, $nm ? 1 : max(1, (int)$r['terms']), $r['startDate'],
                $r['propertyAddress'] !== '' ? $r['propertyAddress'] : null, $officerId,
                $r['bank'], $r['annualRate'],
                $r['project'] !== '' ? mb_substr($r['project'], 0, 255) : null,
                $r['phase'] !== '' ? mb_substr($r['phase'], 0, 120) : null,
                $r['block'] !== '' ? mb_substr($r['block'], 0, 50) : null,
                $r['lot'] !== '' ? mb_substr($r['lot'], 0, 50) : null,
                $needs, $r['legacyCode'], $r['buyerCode'] ? mb_substr($r['buyerCode'], 0, 30) : null,
                $r['company'] ? mb_substr($r['company'], 0, 20) : null,
                $r['branch'] ? mb_substr($r['branch'], 0, 60) : null,
                $r['financing'] ? mb_substr($r['financing'], 0, 60) : null,
                $r['receivableStatus'] ? mb_substr($r['receivableStatus'], 0, 60) : null,
                $r['collectionType'] ? mb_substr($r['collectionType'], 0, 60) : null,
                $r['salesOfficer'] ? mb_substr($r['salesOfficer'], 0, 100) : null,
                $r['rsDate'], $r['pdc'] ? mb_substr($r['pdc'], 0, 20) : null,
                $r['status'], $r['remarks'], (float)$r['monthly'] <= 0.009 ? null : $r['monthly'],
                $balanceIn, $asOf,
                json_encode($r['raw'], JSON_UNESCAPED_UNICODE),
                $now, $officerId, $batchId,
                $nm ? 1 : 0, json_encode($r['projection'] ?: new stdClass()),
            ]);
            $contractId = (int)$pdo->lastInsertId();
            $imported++;
            $totalBalance += (float)$r['openingBalance'];
            if ($needs) $incomplete++;

            // Account status chosen in a skipped-row Review / Edit (or any
            // preview override) is stamped on the new account and audited.
            if (!empty($r['accountClass'])) {
                $pdo->prepare("UPDATE contracts SET account_class = ?, account_class_source = 'import', account_class_at = NOW(), account_class_by = ? WHERE id = ?")
                    ->execute([$r['accountClass'], $officerId, $contractId]);
                imp_audit($pdo, 'account.status_set', $officerId, (string)$officer['full_name'], [
                    'contractId' => $contractId, 'status' => $r['accountClass'], 'source' => 'import'
                ]);
            }

            // Register the unit (sold — it is an ongoing account) unless the
            // inventory already has it, in which case only link the contract.
            if ($r['propertyAddress'] !== '') {
                $label = mb_substr($r['propertyAddress'], 0, 255);
                $findUnit->execute([$label]);
                $unit = $findUnit->fetch();
                if ($unit) {
                    $uid = (int)$unit['id'];
                    if (!array_key_exists($uid, $unitLinks) && !in_array($uid, $createdUnitIds, true)) {
                        $unitLinks[$uid] = $unit['current_contract_id'] !== null ? (int)$unit['current_contract_id'] : null;
                    }
                    $linkUnit->execute([$contractId, $uid]);
                } else {
                    $insUnit->execute([
                        $label,
                        $r['project'] !== '' ? mb_substr($r['project'], 0, 255) : null,
                        $r['phase'] !== '' ? mb_substr($r['phase'], 0, 120) : null,
                        $r['block'] !== '' ? mb_substr($r['block'], 0, 255) : null,
                        $r['lot'] !== '' ? mb_substr($r['lot'], 0, 100) : null,
                        $contractId,
                    ]);
                    $unitsCreated++;
                    $createdUnitIds[] = (int)$pdo->lastInsertId();
                }
            }

            if ($r['payment']) {
                $p = $r['payment'];
                $insPayment->execute([
                    'CON-' . $contractId, $p['amount'], 'Imported (Excel)', $p['date'], $p['orNumber'],
                    'Imported from the collection Excel (' . $result['cutoff']['label'] . ' collection)'
                        . ($p['orNumber'] === 'FOR OR' ? ' — OR not yet issued' : ''),
                    $officerId,
                    $p['orNumber'] !== 'FOR OR' ? $p['orNumber'] : null,
                ]);
                $paymentsAdded++;
                $totalCollected += (float)$p['amount'];
            }
        }

        $pdo->prepare(
            'UPDATE import_batches SET contracts_count = ?, payments_count = ?, total_balance = ?, total_collected = ?,
                    unit_ids_created = ?, unit_links = ?, file_rows = ?, skipped_rows = ?, already_rows = ?, updated_count = ?,
                    already_balance = ?, already_collected = ?, already_payments = ?, removed_count = ? WHERE id = ?'
        )->execute([
            // Totals = this whole file (new + already-in accounts), so the batch
            // row matches its Excel; contracts_count stays the NEW accounts.
            $imported, $paymentsAdded + $alreadyPays, round($totalBalance + $alreadyBal, 2), round($totalCollected + $alreadyCol, 2),
            json_encode($createdUnitIds), json_encode((object)$unitLinks),
            count($result['rows']), json_encode($skipped, JSON_UNESCAPED_UNICODE), $alreadyIn, count($updated),
            round($alreadyBal, 2), round($alreadyCol, 2), $alreadyPays, count($removed), $batchId,
        ]);

        // Safety net — re-read what was just written and refuse the whole
        // import if any account is not this clerk's: wrong owner, or the
        // saved Excel row names a different Collection Officer.
        $check = $pdo->prepare('SELECT id, client_name, officer_id, legacy_data FROM contracts WHERE import_batch_id = ?');
        $check->execute([$batchId]);
        $wrong = [];
        foreach ($check->fetchAll() as $row) {
            $raw = json_decode((string)$row['legacy_data'], true) ?: [];
            $excelOfficer = strtoupper(trim((string)($raw['Collection Officer'] ?? '')));
            if ((string)$row['officer_id'] !== $officerId || ($excelOfficer !== '' && $excelOfficer !== strtoupper((string)$officer['officer_code']))) {
                $wrong[] = $row['client_name'] . ' (' . ($excelOfficer ?: '?') . ')';
            }
        }
        if ($wrong || count($toImport) !== $imported) {
            throw new RuntimeException('Safety check failed — ' . count($wrong) . ' account(s) did not belong to ' . $officer['officer_code']
                . ($wrong ? ': ' . implode(', ', array_slice($wrong, 0, 5)) : '') . '. Nothing was imported.');
        }

        try {
            $pdo->prepare(
                'INSERT INTO audit_logs (action, contract_id, from_status, to_status, actor_id, actor_name, details)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute(['contracts.imported', null, null, null, $officerId, (string)$officer['full_name'], json_encode([
                'batchId' => $batchId,
                'cutoff' => $result['cutoff']['label'],
                'imported' => $imported,
                'payments' => $paymentsAdded,
                'incomplete' => $incomplete,
            ])]);
        } catch (Throwable $e) { /* audit is best-effort */ }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Batch #' . $batchId . ': ' . $imported . ' new account' . ($imported === 1 ? '' : 's') . ' imported'
            . ($updated ? ', ' . count($updated) . ' existing account' . (count($updated) === 1 ? '' : 's') . ' updated' : '')
            . ($removed ? ', ' . count($removed) . ' account' . (count($removed) === 1 ? '' : 's') . ' no longer in the file taken out of the reports' : '')
            . ' — review and confirm it below.',
        'batchId' => $batchId,
        'imported' => $imported,
        'updated' => count($updated),
        'removed' => count($removed),
        'payments' => $paymentsAdded + $updatePayments,
        'incomplete' => $incomplete,
        'unitsCreated' => $unitsCreated,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Import failed: ' . $e->getMessage()]);
}
