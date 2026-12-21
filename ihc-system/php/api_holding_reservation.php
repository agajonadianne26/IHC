<?php
declare(strict_types=1);
require_once __DIR__ . '/db-config.php';
require_once __DIR__ . '/prospect-clients.php';
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
$authUser = ihc_require_auth(['admin', 'clerk', 'inventory_admin']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') ihc_require_csrf();

// All date()/expiry math must agree with the Node cron (Asia/Manila).
date_default_timezone_set('Asia/Manila');

// ---------------------------------------------------------------------
// DB connection — inline PDO like the rest of the codebase (AGENTS.md:18)
// ---------------------------------------------------------------------
try {
    $pdo = ihc_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success'=>false,'message'=>'Database connection failed.']);
    exit;
}

// ---------------------------------------------------------------------
// Self-heal: ensure 005 tables exist even if migration not yet run
// (pattern from php/api_auth.php:31, backend/db.php:60)
// ---------------------------------------------------------------------
function ensureHoldingTables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS property_units (
      id INT AUTO_INCREMENT PRIMARY KEY,
      project VARCHAR(255) NULL, phase VARCHAR(120) NULL, building VARCHAR(255) NULL, unit_number VARCHAR(100) NULL,
      model_type VARCHAR(120) NULL, lot_area VARCHAR(100) NULL, floor_area VARCHAR(100) NULL,
      display_label VARCHAR(255) NOT NULL, status ENUM('AVAILABLE','ON HOLD','RESERVED','SOLD') NOT NULL DEFAULT 'AVAILABLE',
      current_client_id INT NULL, current_contract_id INT NULL, current_holding_fee_id INT NULL, current_reservation_fee_id INT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_property_units_label (display_label), KEY idx_property_units_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS holding_fees (
      id INT AUTO_INCREMENT PRIMARY KEY, contract_id INT NOT NULL, client_id INT NULL, property_unit_id INT NULL,
      amount DECIMAL(12,2) NOT NULL, payment_method VARCHAR(100) NOT NULL, payment_date DATE NOT NULL,
      reference_number VARCHAR(100) NULL, or_number VARCHAR(100) NULL, start_date DATE NOT NULL, expiration_date DATE NOT NULL,
      status ENUM('PENDING','PAID','EXPIRED','REFUNDED','FORFEITED','CONVERTED','CANCELLED') NOT NULL DEFAULT 'PENDING',
      remarks TEXT NULL, proof_path VARCHAR(500) NULL, proof_name VARCHAR(255) NULL, processed_by VARCHAR(100) NULL,
      converted_to_reservation_id INT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY idx_hf_contract (contract_id), KEY idx_hf_unit (property_unit_id), KEY idx_hf_status_exp (status, expiration_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS reservation_fees (
      id INT AUTO_INCREMENT PRIMARY KEY, contract_id INT NOT NULL, property_unit_id INT NULL, client_id INT NULL, holding_fee_id INT NULL,
      amount DECIMAL(12,2) NOT NULL, payment_method VARCHAR(100) NOT NULL, payment_date DATE NOT NULL,
      reference_number VARCHAR(100) NULL, or_number VARCHAR(100) NULL, status ENUM('PENDING','PAID','CANCELLED','REFUNDED') NOT NULL DEFAULT 'PENDING',
      remarks TEXT NULL, proof_path VARCHAR(500) NULL, proof_name VARCHAR(255) NULL, processed_by VARCHAR(100) NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY idx_rf_contract (contract_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (
      id INT AUTO_INCREMENT PRIMARY KEY, action VARCHAR(80) NOT NULL, contract_id INT NULL, holding_fee_id INT NULL, reservation_fee_id INT NULL,
      property_unit_id INT NULL, from_status VARCHAR(30) NULL, to_status VARCHAR(30) NULL, actor_id VARCHAR(100) NULL, actor_name VARCHAR(255) NULL,
      details JSON NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_audit_contract (contract_id), KEY idx_audit_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS business_rules (
      rule_key VARCHAR(80) PRIMARY KEY, rule_value VARCHAR(255) NOT NULL, description TEXT NULL,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("INSERT IGNORE INTO business_rules (rule_key,rule_value,description) VALUES
      ('holding_fee.default_days','30','Default hold window'),('holding_fee.expire_makes_available','1','1=EXPIRED->AVAILABLE'),
      ('holding_fee.convert_on_reservation','1','1=reservation PAID marks holding CONVERTED'),('holding_fee.refundable','0',''),('reservation_fee.refundable','1',''),
      ('holding_fee.allow_direct_reservation','0','1=allow reservation without prior active hold'),('business_rules.version','6','Migration marker')");
    // Self-heal property_units descriptive columns (added for address<->phase/block/lot autofill)
    try {
        $cols=[]; foreach($pdo->query('SHOW COLUMNS FROM property_units') as $c) $cols[strtolower($c['Field'])]=true;
        if(!isset($cols['phase']))         $pdo->exec('ALTER TABLE property_units ADD COLUMN phase VARCHAR(120) NULL AFTER project');
        if(!isset($cols['model_type']))   $pdo->exec('ALTER TABLE property_units ADD COLUMN model_type VARCHAR(120) NULL AFTER unit_number');
        if(!isset($cols['lot_area']))     $pdo->exec('ALTER TABLE property_units ADD COLUMN lot_area VARCHAR(100) NULL AFTER model_type');
        if(!isset($cols['floor_area']))   $pdo->exec('ALTER TABLE property_units ADD COLUMN floor_area VARCHAR(100) NULL AFTER lot_area');
    } catch(Throwable $e){ /* self-heal must not block */ }
    // Backfill property_units from existing contracts (idempotent)
    try { $pdo->exec("INSERT IGNORE INTO property_units (display_label, status, current_contract_id) SELECT DISTINCT TRIM(property_address), 'AVAILABLE', id FROM contracts WHERE property_address IS NOT NULL AND TRIM(property_address) <> ''"); } catch(Throwable $e){}
    // One-time fill of the descriptive columns from the matching contract row,
    // so the New Contract autofill has project/phase/block/lot to work with.
    // Gated by business_rules so it runs exactly once: afterwards these columns
    // belong to the Property Inventory editor, not to whatever a contract says.
    try {
        $done=$pdo->prepare('SELECT rule_value FROM business_rules WHERE rule_key=?');
        $done->execute(['property_units.descriptive_backfill']);
        $row=$done->fetch();
        if(!$row){
            $st=$pdo->prepare("SELECT u.id, u.display_label, u.project, u.phase, u.building, u.unit_number,
                                      c.project_name, c.project_phase, c.block_no, c.lot_no,
                                      c.model_type, c.lot_area, c.floor_area
                               FROM property_units u
                               LEFT JOIN contracts c
                                 ON c.id = u.current_contract_id
                                 OR (u.current_contract_id IS NULL AND TRIM(c.property_address) = u.display_label)
                              GROUP BY u.id, u.display_label, u.project, u.phase, u.building, u.unit_number,
                                       c.project_name, c.project_phase, c.block_no, c.lot_no,
                                       c.model_type, c.lot_area, c.floor_area");
            $st->execute();
            $upd=$pdo->prepare('UPDATE property_units SET project=?, phase=?, building=?, unit_number=?, model_type=?, lot_area=?, floor_area=? WHERE id=?');
            foreach($st as $r){
                // contract columns win, then parse whatever is embedded in the label
                $label=(string)$r['display_label'];
                $upd->execute([
                    $r['project'] ?: ($r['project_name'] ?: null),
                    $r['phase'] ?: ($r['project_phase'] ?: property_label_part($label, 'phase')),
                    $r['building'] ?: ($r['block_no'] ?: property_label_part($label, 'block')),
                    $r['unit_number'] ?: ($r['lot_no'] ?: property_label_part($label, 'lot')),
                    $r['model_type'] ?: null,
                    $r['lot_area'] ?: null,
                    $r['floor_area'] ?: null,
                    (int)$r['id'],
                ]);
            }
            $pdo->prepare("INSERT INTO business_rules (rule_key,rule_value,description) VALUES ('property_units.descriptive_backfill','1','One-time fill of project/phase/block/lot from contracts') ON DUPLICATE KEY UPDATE rule_value='1'")->execute();
        }
    } catch(Throwable $e){ /* descriptive backfill is best-effort */ }
    // Upgrade legacy holding_fees table (officer_id, proof_data_url, varchar status) to new schema if needed
    try {
        $cols=[]; foreach($pdo->query('SHOW COLUMNS FROM holding_fees') as $c) $cols[strtolower($c['Field'])]=true;
        if(!isset($cols['client_id'])) $pdo->exec('ALTER TABLE holding_fees ADD COLUMN client_id INT NULL AFTER contract_id');
        if(!isset($cols['property_unit_id'])) $pdo->exec('ALTER TABLE holding_fees ADD COLUMN property_unit_id INT NULL AFTER client_id');
        if(!isset($cols['reference_number'])) $pdo->exec('ALTER TABLE holding_fees ADD COLUMN reference_number VARCHAR(100) NULL AFTER payment_date');
        if(!isset($cols['start_date'])) { $pdo->exec('ALTER TABLE holding_fees ADD COLUMN start_date DATE NULL AFTER or_number'); try{ $pdo->exec("UPDATE holding_fees SET start_date=payment_date WHERE start_date IS NULL AND payment_date IS NOT NULL"); }catch(Throwable $e){} }
        if(!isset($cols['expiration_date'])) { $pdo->exec('ALTER TABLE holding_fees ADD COLUMN expiration_date DATE NULL AFTER start_date'); try{ $pdo->exec("UPDATE holding_fees SET expiration_date=DATE_ADD(payment_date, INTERVAL 30 DAY) WHERE expiration_date IS NULL AND payment_date IS NOT NULL"); }catch(Throwable $e){} }
        if(!isset($cols['processed_by'])) $pdo->exec('ALTER TABLE holding_fees ADD COLUMN processed_by VARCHAR(100) NULL AFTER proof_name');
        if(!isset($cols['converted_to_reservation_id'])) $pdo->exec('ALTER TABLE holding_fees ADD COLUMN converted_to_reservation_id INT NULL AFTER processed_by');
        if(!isset($cols['proof_path'])) $pdo->exec('ALTER TABLE holding_fees ADD COLUMN proof_path VARCHAR(500) NULL AFTER remarks');
        if(!isset($cols['payment_mode'])) $pdo->exec("ALTER TABLE holding_fees ADD COLUMN payment_mode VARCHAR(20) NULL AFTER status");
        // Normalize lowercase statuses before ENUM conversion
        try{ $pdo->exec("UPDATE holding_fees SET status=UPPER(status) WHERE LOWER(status) IN ('pending','paid','cancelled')"); }catch(Throwable $e){}
        try{ $pdo->exec("UPDATE holding_fees SET status='PENDING' WHERE status NOT IN ('PENDING','PAID','EXPIRED','REFUNDED','FORFEITED','CONVERTED','CANCELLED')"); }catch(Throwable $e){}
        // Convert VARCHAR status to ENUM if needed
        $type=''; foreach($pdo->query("SHOW COLUMNS FROM holding_fees LIKE 'status'") as $c) $type=strtolower($c['Type']);
        if(strpos($type,'varchar')!==false){
            $pdo->exec("ALTER TABLE holding_fees MODIFY COLUMN status ENUM('PENDING','PAID','EXPIRED','REFUNDED','FORFEITED','CONVERTED','CANCELLED') NOT NULL DEFAULT 'PENDING'");
        }
        // Ensure indexes
        $hasIdx=function(string $n) use ($pdo): bool { foreach($pdo->query("SHOW INDEX FROM holding_fees") as $r) if($r['Key_name']===$n) return true; return false; };
        if(!$hasIdx('idx_hf_contract')) $pdo->exec('ALTER TABLE holding_fees ADD KEY idx_hf_contract (contract_id)');
        if(!$hasIdx('idx_hf_unit')) $pdo->exec('ALTER TABLE holding_fees ADD KEY idx_hf_unit (property_unit_id)');
        if(!$hasIdx('idx_hf_status_exp')) $pdo->exec('ALTER TABLE holding_fees ADD KEY idx_hf_status_exp (status, expiration_date)');
        if(!$hasIdx('idx_hf_created')) $pdo->exec('ALTER TABLE holding_fees ADD KEY idx_hf_created (created_at)');
        // One-time migration of legacy proof_data_url base64 to file if proof_path empty
        if(isset($cols['proof_data_url'])){
            try{
                foreach($pdo->query("SELECT id, proof_data_url, proof_name FROM holding_fees WHERE proof_data_url IS NOT NULL AND proof_data_url<>'' AND (proof_path IS NULL OR proof_path='') LIMIT 20") as $r){
                    $dataUrl=$r['proof_data_url']; if(strpos($dataUrl,'data:')!==0) continue;
                    $comma=strpos($dataUrl,','); if($comma===false) continue;
                    $meta=substr($dataUrl,5,$comma-5); $ext='png';
                    if(strpos($meta,'jpeg')!==false) $ext='jpg'; elseif(strpos($meta,'png')!==false) $ext='png'; elseif(strpos($meta,'pdf')!==false) $ext='pdf';
                    elseif(strpos($meta,'gif')!==false) $ext='gif'; elseif(strpos($meta,'webp')!==false) $ext='webp';
                    $b64=substr($dataUrl,$comma+1); $bin=@base64_decode($b64,true); if($bin===false) continue;
                    $dir=__DIR__.'/../uploads/holding_fees'; if(!is_dir($dir)) @mkdir($dir,0755,true);
                    $fname='proof_migrated_'.$r['id'].'_'.bin2hex(random_bytes(4)).'.'.$ext;
                    $path=$dir.'/'.$fname; if(@file_put_contents($path,$bin)===false) continue;
                    $pdo->prepare('UPDATE holding_fees SET proof_path=?, proof_name=COALESCE(proof_name,?) WHERE id=?')->execute(['uploads/holding_fees/'.$fname, $r['proof_name'] ?: 'proof.'.$ext, $r['id']]);
                }
            }catch(Throwable $e){}
        }
    } catch(Throwable $e){ /* self-heal must not block */ }
}
ensureHoldingTables($pdo);
// Prospect clients: buyers registered through a Holding Fee / Reservation
// before a contract exists (New Contract → Select Client dropdown).
prospect_ensure_tables($pdo);

// ---------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------
function getBusinessRule(PDO $pdo, string $key, string $def): string {
    $st=$pdo->prepare('SELECT rule_value FROM business_rules WHERE rule_key=?'); $st->execute([$key]);
    $r=$st->fetch(); return $r ? (string)$r['rule_value'] : $def;
}
function audit(PDO $pdo, string $action, ?int $contractId, ?int $hfId, ?int $rfId, ?int $unitId, ?string $from, ?string $to, ?string $actorId, ?string $actorName, $details=null): void {
    try{
        $pdo->prepare('INSERT INTO audit_logs (action,contract_id,holding_fee_id,reservation_fee_id,property_unit_id,from_status,to_status,actor_id,actor_name,details) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$action,$contractId,$hfId,$rfId,$unitId,$from,$to,$actorId,$actorName, $details!==null? json_encode($details, JSON_UNESCAPED_UNICODE): null]);
    }catch(Throwable $e){ /* audit must not break main flow */ }
}
function normalizeContractId($v): ?int {
    if(!is_string($v) && !is_numeric($v)) return null;
    if(preg_match('/(\d+)\s*$/',(string)$v,$m)){ $id=(int)$m[1]; return $id>0?$id:null; }
    return null;
}
function normalizeUnitLabel(string $label): string {
    $label = strtolower(str_replace([',', '.'], '', trim($label)));
    $label = preg_replace('/\bblk\b/', 'block', $label) ?? $label;
    return preg_replace('/\s+/', ' ', trim($label)) ?? trim($label);
}
function matchUnitLabels(array $rows, string $query, string $labelKey): array {
    $exact = [];
    foreach($rows as $row){
        if(normalizeUnitLabel((string)($row[$labelKey] ?? '')) === $query) $exact[] = $row;
    }
    if($exact) return $exact;

    $partial = [];
    foreach($rows as $row){
        $label = normalizeUnitLabel((string)($row[$labelKey] ?? ''));
        if($label !== '' && (strpos($label, $query) !== false || strpos($query, $label) !== false)) $partial[] = $row;
    }
    return $partial;
}
function getOrCreateUnit(PDO $pdo, string $label, ?int $contractId): ?array {
    $label=trim($label); if($label==='') return null;
    $st=$pdo->prepare('SELECT * FROM property_units WHERE display_label=? LIMIT 1'); $st->execute([$label]); $row=$st->fetch();
    if($row) return $row;
    try{
        $pdo->prepare('INSERT INTO property_units (display_label,status,current_contract_id) VALUES (?,?,?)')->execute([$label,'AVAILABLE',$contractId]);
        $id=(int)$pdo->lastInsertId();
        $st=$pdo->prepare('SELECT * FROM property_units WHERE id=?'); $st->execute([$id]); return $st->fetch() ?: null;
    }catch(Throwable $e){ $st=$pdo->prepare('SELECT * FROM property_units WHERE display_label=? LIMIT 1'); $st->execute([$label]); return $st->fetch() ?: null; }
}
function property_label_part(string $label, string $part): ?string {
    if(preg_match('/\b'.preg_quote($part,'/').'\s*([A-Za-z0-9_-]+)/i', $label, $m)) return trim($m[1]);
    return null;
}
function property_search_shape(array $r): array {
    return [
        'id'          => (int)$r['id'],
        'displayLabel'=> $r['display_label'],
        'project'     => $r['project'] ?: null,
        'phase'       => $r['phase'] ?: null,
        'block'       => $r['building'] ?: null,
        'lot'         => $r['unit_number'] ?: null,
        'modelType'   => $r['model_type'] ?: null,
        'lotArea'     => $r['lot_area'] ?: null,
        'floorArea'   => $r['floor_area'] ?: null,
        'status'      => $r['status'],
        'contractId'  => isset($r['current_contract_id']) ? (int)$r['current_contract_id'] : null,
        'createdAt'   => $r['created_at'] ?? null,
        'updatedAt'   => $r['updated_at'] ?? null,
    ];
}

// Normalizes the descriptive fields shared by every unit write. Returns
// [display_label, project, phase, building, unit_number, model, lot, floor].
// An omitted key keeps the value from $base (partial update); a key present
// but empty clears the column.
function property_unit_fields(array $src, array $base = []): array {
    $specs = [
        [['displayLabel','display_label'], 'display_label', 255],
        [['project','project_name'],      'project',       255],
        [['phase','project_phase'],       'phase',         120],
        [['block','building'],            'building',      255],
        [['lot','unit_number'],           'unit_number',   100],
        [['modelType','model_type'],      'model_type',    120],
        [['lotArea','lot_area'],          'lot_area',      100],
        [['floorArea','floor_area'],      'floor_area',    100],
    ];
    $out = [];
    foreach($specs as list($keys, $column, $max)){
        $found = false; $val = '';
        foreach($keys as $k){
            if(array_key_exists($k, $src)){ $val = $src[$k]; $found = true; break; }
        }
        if(!$found && array_key_exists($column, $base)) $val = $base[$column];
        $val = is_string($val) ? trim($val) : '';
        $out[] = $val === '' ? null : mb_substr($val, 0, $max);
    }
    return $out;
}
function getUnitById(PDO $pdo, int $id): ?array {
    $st=$pdo->prepare('SELECT * FROM property_units WHERE id=?'); $st->execute([$id]); $r=$st->fetch(); return $r?:null;
}
function resolveOfficerName(PDO $pdo, ?string $officerId): ?string {
    if(!$officerId) return null;
    $st=$pdo->prepare('SELECT full_name FROM officers WHERE id=? LIMIT 1'); $st->execute([$officerId]); $r=$st->fetch(); return $r ? (string)$r['full_name'] : null;
}
// Access control for Property Inventory mutations (granular RBAC, 2026-10).
// Role matrix:
//   admin           -> READ-ONLY viewer of the Property Inventory (list,
//                      filters, search, read-only details modal).
//   inventory_admin -> full CRUD (add / edit / delete / status change),
//                      e.g. Ms. Rea who manages the Property Inventory.
// The request actor fields are replaced with identity from the authenticated
// PHP session before these role checks run.
function resolve_officer_role(PDO $pdo, ?string $actorId, ?string $actorEmail=null): ?string {
    $role=null;
    if($actorId!==null && $actorId!==''){
        $st=$pdo->prepare('SELECT role FROM officers WHERE id=? LIMIT 1'); $st->execute([$actorId]); $r=$st->fetch();
        if($r) $role=strtolower(trim((string)$r['role']));
    }
    if($role===null && $actorEmail!==null && $actorEmail!==''){
        $st=$pdo->prepare('SELECT role FROM officers WHERE LOWER(email)=? LIMIT 1'); $st->execute([strtolower($actorEmail)]); $r=$st->fetch();
        if($r) $role=strtolower(trim((string)$r['role']));
    }
    return $role;
}
function require_officer_role(PDO $pdo, ?string $actorId, ?string $actorEmail, array $allowedRoles, string $deniedMessage): void {
    $role = resolve_officer_role($pdo, $actorId, $actorEmail);
    if($role===null || !in_array($role, $allowedRoles, true)){
        http_response_code(403);
        echo json_encode(['success'=>false,'message'=>$deniedMessage]);
        exit;
    }
}
// WRITE gate — Property Inventory add / edit / delete (create_unit /
// update_unit / delete_unit). inventory_admin ONLY: a plain admin session is
// a read-only viewer of this module and is rejected here with 403, as is any
// clerk/client/unknown actor.
function require_inventory_writer(PDO $pdo, ?string $actorId, ?string $actorEmail=null): void {
    require_officer_role($pdo, $actorId, $actorEmail, ['inventory_admin'],
        'Permission denied: adding, editing and deleting Property Inventory records is restricted to the Property Inventory administrator (inventory_admin). Admin has view-only access.');
}
// STATUS gate — unit_status_update (§13 Property / Unit Status panel +
// Holding & Reservation lifecycle): admin + inventory_admin.
function require_inventory_role(PDO $pdo, ?string $actorId, ?string $actorEmail=null): void {
    require_officer_role($pdo, $actorId, $actorEmail, ['admin','inventory_admin'],
        'Permission denied: only Admin and the Inventory Administrator can change Property Inventory status.');
}
function require_clerk_fee_access(PDO $pdo, string $table, int $feeId, array $user): void {
    if ($user['role'] !== 'clerk' || $feeId <= 0) return;
    if ($table === 'holding_fees') {
        $st = $pdo->prepare('SELECT contract_id, officer_id, processed_by FROM holding_fees WHERE id = ? LIMIT 1');
    } else {
        $st = $pdo->prepare('SELECT contract_id, processed_by FROM reservation_fees WHERE id = ? LIMIT 1');
    }
    $st->execute([$feeId]);
    $fee = $st->fetch();
    if (!$fee) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Fee record not found.']);
        exit;
    }
    if ($fee['contract_id'] !== null) {
        ihc_require_contract_access($pdo, (int)$fee['contract_id'], $user);
        return;
    }
    $officerId = (string)$user['officerId'];
    if ((string)($fee['officer_id'] ?? '') !== $officerId
        && (string)($fee['processed_by'] ?? '') !== $officerId) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Fee record not found.']);
        exit;
    }
}
function require_clerk_prospect_access(PDO $pdo, int $prospectId, array $user): void {
    if ($user['role'] !== 'clerk' || $prospectId <= 0) return;
    $officerId = (string)$user['officerId'];
    $st = $pdo->prepare(
        'SELECT p.id FROM prospect_clients p
         WHERE p.id = ? AND (
             EXISTS (SELECT 1 FROM holding_fees hf WHERE hf.prospect_client_id = p.id AND (hf.officer_id = ? OR hf.processed_by = ?))
             OR EXISTS (SELECT 1 FROM reservation_fees rf WHERE rf.prospect_client_id = p.id AND rf.processed_by = ?)
         ) LIMIT 1'
    );
    $st->execute([$prospectId, $officerId, $officerId, $officerId]);
    if (!$st->fetch()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Client record not found.']);
        exit;
    }
}
function fetchContract(PDO $pdo, int $id): ?array {
    $st=$pdo->prepare('SELECT c.*, o.full_name AS officer_name FROM contracts c LEFT JOIN officers o ON o.id=c.officer_id WHERE c.id=? LIMIT 1');
    $st->execute([$id]); $r=$st->fetch(); return $r?:null;
}
function parseInput(): array {
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'multipart/form-data') !== false || stripos($ct, 'application/x-www-form-urlencoded') !== false) {
        // For file uploads, fields come via $_POST; also support JSON-encoded field named 'data'
        $data = $_POST;
        if (isset($data['data']) && is_string($data['data'])) {
            $decoded = json_decode($data['data'], true);
            if (is_array($decoded)) $data = array_merge($decoded, $data);
        }
        // Normalize: handle camelCase vs snake
        return $data;
    }
    $raw=file_get_contents('php://input') ?: '';
    $j=json_decode($raw,true);
    return is_array($j)?$j:[];
}
function expireStaleHolds(PDO $pdo): int {
    // Lazy expiration sweep — called on every GET and from cronJobs.js
    $expireMakesAvail = getBusinessRule($pdo,'holding_fee.expire_makes_available','1') === '1';
    $today=date('Y-m-d');
    $st=$pdo->prepare("SELECT * FROM holding_fees WHERE status IN ('PENDING','PAID') AND expiration_date < ? AND converted_to_reservation_id IS NULL");
    $st->execute([$today]); $rows=$st->fetchAll();
    $count=0;
    foreach($rows as $r){
        $pdo->prepare("UPDATE holding_fees SET status='EXPIRED', updated_at=NOW() WHERE id=?")->execute([$r['id']]);
        if($expireMakesAvail && $r['property_unit_id']){
            $pdo->prepare("UPDATE property_units SET status='AVAILABLE', current_holding_fee_id=NULL, updated_at=NOW() WHERE id=? AND status='ON HOLD'")->execute([$r['property_unit_id']]);
            audit($pdo,'unit.status_changed',(int)$r['contract_id'],(int)$r['id'],null,(int)$r['property_unit_id'],'ON HOLD','AVAILABLE',null,null,['reason'=>'holding expired','holding_id'=>$r['id']]);
        }
        audit($pdo,'holding_fee.expired',(int)$r['contract_id'],(int)$r['id'],null,$r['property_unit_id']? (int)$r['property_unit_id']:null,$r['status'],'EXPIRED',null,null,['expiration_date'=>$r['expiration_date']]);
        $count++;
    }
    return $count;
}
function validateDateStr(string $d): bool {
    $dt=DateTime::createFromFormat('!Y-m-d',$d); return $dt && $dt->format('Y-m-d')===$d;
}
function handleProofUpload(): array {
    // Returns [proof_path, proof_name] or [null,null]
    if (!isset($_FILES['proof']) || !is_array($_FILES['proof']) || ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null,null];
    }
    $f=$_FILES['proof'];
    if(($f['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) throw new RuntimeException('Proof upload failed.');
    if($f['size'] > 600*1024) throw new RuntimeException('Proof file too large — keep it under 600 KB.');
    $allowed=['image/jpeg','image/png','image/gif','image/webp','application/pdf'];
    $mime = mime_content_type($f['tmp_name']) ?: ($f['type'] ?? '');
    // Fallback: check extension
    if(!in_array($mime,$allowed,true)){
        $ext=strtolower(pathinfo($f['name'],PATHINFO_EXTENSION));
        $extMap=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp','pdf'=>'application/pdf'];
        if(!isset($extMap[$ext]) || !in_array($extMap[$ext],$allowed,true)) throw new RuntimeException('Unsupported proof file type. Use JPEG/PNG/GIF/WebP/PDF.');
        $mime=$extMap[$ext];
    }
    $dir = __DIR__ . '/../uploads/holding_fees';
    if(!is_dir($dir)) @mkdir($dir,0755,true);
    $ext = pathinfo($f['name'], PATHINFO_EXTENSION);
    $name = 'proof_'.date('Ymd_His').'_'.bin2hex(random_bytes(4)).($ext?'.'.$ext:'');
    $dest = $dir.'/'.$name;
    if(!@move_uploaded_file($f['tmp_name'],$dest)) throw new RuntimeException('Could not save proof file.');
    return ['uploads/holding_fees/'.$name, $f['name']];
}

// ---------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------
try{
    $method=$_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? $_POST['action'] ?? null;
    $input = parseInput();
    if(!$action && isset($input['action'])) $action=(string)$input['action'];
    if ($authUser['role'] === 'inventory_admin'
        && !in_array($action, ['property_units', 'property_search', 'property_resolve', 'property_unit', 'create_unit', 'update_unit', 'delete_unit', 'unit_status_update'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Property Inventory access is required.']);
        exit;
    }
    if ($action === 'audit_logs' && $authUser['role'] !== 'admin') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Admin access is required.']);
        exit;
    }
    if ($action === 'business_rules_update' && $authUser['role'] !== 'admin') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Admin access is required.']);
        exit;
    }
    $actorId = (string)($authUser['officerId'] ?? '');
    $input['actorId'] = $actorId;
    $input['actorEmail'] = (string)$authUser['email'];
    $input['actorName'] = (string)$authUser['name'];
    $input['processedBy'] = $actorId;
    $input['processed_by'] = $actorId;
    if ($authUser['role'] === 'clerk') {
        $input['officerId'] = $actorId;
        $_GET['officerId'] = $actorId;
        $_POST['officerId'] = $actorId;
    }
    if ($authUser['role'] === 'clerk') {
        $contractRef = $input['contractId'] ?? $input['contract_id'] ?? $_GET['contractId'] ?? null;
        $contractId = normalizeContractId($contractRef);
        if ($contractId !== null) ihc_require_contract_access($pdo, $contractId, $authUser);

        if (in_array($action, ['create_holding_fee', 'update_holding_fee', 'create_reservation_fee', 'update_reservation_fee'], true)) {
            $prospectId = (int)($input['prospectClientId'] ?? $input['prospect_client_id'] ?? 0);
            require_clerk_prospect_access($pdo, $prospectId, $authUser);
        }
        if ($action === 'update_holding_fee' || $action === 'update_holding_status') {
            $feeId = (int)($input['id'] ?? $input['holdingFeeId'] ?? 0);
            require_clerk_fee_access($pdo, 'holding_fees', $feeId, $authUser);
        }
        if ($action === 'update_reservation_fee' || $action === 'update_reservation_status') {
            $feeId = (int)($input['id'] ?? $input['reservationFeeId'] ?? 0);
            require_clerk_fee_access($pdo, 'reservation_fees', $feeId, $authUser);
        }
    }

    // Always sweep expired holds on read paths (best-effort)
    if($method==='GET') { try{ expireStaleHolds($pdo); }catch(Throwable $e){} }

    // ---- GET actions ----
    if($method==='GET'){
        // Dashboard summary §12
        if($action==='dashboard_summary'){
            expireStaleHolds($pdo);
            $officerId = isset($_GET['officerId']) ? trim((string)$_GET['officerId']) : '';
            // Counts are scoped to officer's contracts if officerId given; otherwise global.
            // Pre-contract fees keep contract_id NULL, so the officer scope also accepts
            // rows the clerk recorded themselves (processed_by / officer_id).
            $contractIds=[];
            if($officerId!==''){
                $st=$pdo->prepare('SELECT id FROM contracts WHERE officer_id=?'); $st->execute([$officerId]);
                foreach($st->fetchAll() as $r) $contractIds[]=(int)$r['id'];
            } else {
                foreach($pdo->query('SELECT id FROM contracts') as $r) $contractIds[]=(int)$r['id'];
            }
            $in = $contractIds ? implode(',', array_map('intval',$contractIds)) : '0';
            if($officerId!==''){
                $hfWhere = "(hf.contract_id IN ($in) OR hf.processed_by = ? OR hf.officer_id = ?)";
                $hfScopeParams = [$officerId, $officerId];
            } else {
                $hfWhere = '1=1';
                $hfScopeParams = [];
            }
            $hfCount = function(string $extra) use ($pdo, $hfWhere, $hfScopeParams): int {
                try{
                    $st=$pdo->prepare("SELECT COUNT(*) c FROM holding_fees hf WHERE $hfWhere $extra");
                    $st->execute($hfScopeParams);
                    return (int)$st->fetch()['c'];
                }catch(Throwable $e){ return 0; }
            };
            $activeHolds = $hfCount("AND hf.status='PAID' AND hf.expiration_date >= CURDATE()");
            $pendingHolds = $hfCount("AND hf.status='PENDING'");
            $expiringHolds = $hfCount("AND hf.status='PAID' AND hf.expiration_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)");
            $reservedUnits = (int)$pdo->query("SELECT COUNT(*) c FROM property_units WHERE status='RESERVED'".($officerId!==''?" AND (current_contract_id IN ($in) OR current_reservation_fee_id IS NOT NULL OR current_holding_fee_id IS NOT NULL)":''))->fetch()['c'];
            // Fallback: also count via reservation_fees PAID
            $pendingPayments = $hfCount("AND hf.status='PENDING'");
            try{
                if($officerId!==''){
                    $st=$pdo->prepare("SELECT COUNT(*) c FROM reservation_fees rf WHERE (rf.contract_id IN ($in) OR rf.processed_by = ?) AND rf.status='PENDING'");
                    $st->execute([$officerId,$officerId]);
                } else {
                    $st=$pdo->query("SELECT COUNT(*) c FROM reservation_fees rf WHERE rf.status='PENDING'");
                }
                $pendingPayments += (int)$st->fetch()['c'];
            }catch(Throwable $e){}
            $allHolds = $hfCount('');

            try{
                $expSt=$pdo->prepare("SELECT hf.*, COALESCE(c.client_name, hf.client_name, p.full_name) AS client_name,
                                      COALESCE(pu.display_label, hf.property_address, c.property_address) AS unit_label
                               FROM holding_fees hf
                               LEFT JOIN contracts c ON c.id=hf.contract_id
                               LEFT JOIN prospect_clients p ON p.id=hf.prospect_client_id
                               LEFT JOIN property_units pu ON pu.id=hf.property_unit_id
                               WHERE $hfWhere AND hf.status='PAID' AND hf.expiration_date >= CURDATE()
                               ORDER BY hf.expiration_date ASC LIMIT 20");
                $expSt->execute($hfScopeParams);
                $expRows=$expSt->fetchAll();
            }catch(Throwable $e){ $expRows=[]; }
            $expiring=[];
            foreach($expRows as $r){
                $expiring[]=['id'=>(int)$r['id'],'contractId'=>$r['contract_id']!==null?(int)$r['contract_id']:null,'client'=>$r['client_name'],'unit'=>$r['unit_label'],'amount'=>(float)$r['amount'],'expiration'=>$r['expiration_date'],'status'=>$r['status']];
            }
            echo json_encode(['success'=>true,'summary'=>['activeHolds'=>$activeHolds,'expiringHolds'=>$expiringHolds,'reservedUnits'=>$reservedUnits,'pendingPayments'=>$pendingPayments,'pendingHolds'=>$pendingHolds,'allHolds'=>$allHolds],'expiringHolds'=>$expiring]);
            exit;
        }
        if($action==='holding_fees'){
            $officerId = isset($_GET['officerId']) ? trim((string)$_GET['officerId']) : '';
            $contractId = isset($_GET['contractId']) ? normalizeContractId($_GET['contractId']) : null;
            $where=[]; $params=[];
            if($officerId!==''){
                // Scope to officer's contracts, plus the pre-contract fees they recorded
                $st=$pdo->prepare('SELECT id FROM contracts WHERE officer_id=?'); $st->execute([$officerId]);
                $ids=array_map(fn($r)=>(int)$r['id'],$st->fetchAll());
                $inClause = $ids ? implode(',',array_map('intval',$ids)) : '-1';
                $where[]="(hf.contract_id IN ($inClause) OR hf.processed_by = ? OR hf.officer_id = ?)";
                $params[] = $officerId; $params[] = $officerId;
            }
            if($contractId!==null){ $where[]='hf.contract_id=?'; $params[]=$contractId; }
            // LEFT JOIN: a fee can exist before its contract (contract_id NULL) —
            // its client comes from the prospect row / the fee's own snapshot.
            $sql='SELECT hf.*, COALESCE(c.client_name, hf.client_name, p.full_name) AS client_name,
                         COALESCE(c.email, p.email) AS email,
                         COALESCE(c.property_address, hf.property_address, p.property_address) AS property_address,
                         c.officer_id AS contract_officer_id,
                         p.full_name AS prospect_name, p.email AS prospect_email, p.cellphone_number AS prospect_phone,
                         p.client_address AS prospect_address, p.contract_id AS prospect_contract_id, p.source AS prospect_source,
                         pu.display_label AS unit_label, pu.status AS unit_status
                  FROM holding_fees hf
                  LEFT JOIN contracts c ON c.id=hf.contract_id
                  LEFT JOIN prospect_clients p ON p.id=hf.prospect_client_id
                  LEFT JOIN property_units pu ON pu.id=hf.property_unit_id';
            if($where) $sql.=' WHERE '.implode(' AND ',$where);
            $sql.=' ORDER BY hf.created_at DESC, hf.id DESC';
            $st=$pdo->prepare($sql); $st->execute($params);
            $rows=$st->fetchAll();
            $out=[];
            foreach($rows as $r){
                $out[]=[
                    'id'=>(int)$r['id'],
                    'contractId'=>$r['contract_id']!==null?(int)$r['contract_id']:null,
                    'prospectClientId'=>$r['prospect_client_id']!==null?(int)$r['prospect_client_id']:null,
                    'clientName'=>$r['client_name'],'email'=>$r['email'],
                    'clientEmail'=>$r['email'],'clientPhone'=>$r['prospect_phone'],'clientAddress'=>$r['prospect_address'],
                    'propertyAddress'=>$r['unit_label'] ?: $r['property_address'],'unitLabel'=>$r['unit_label'] ?: $r['property_address'],
                    'unitStatus'=>$r['unit_status'],'amount'=>(float)$r['amount'],'paymentMethod'=>$r['payment_method'],
                    'paymentDate'=>$r['payment_date'],'referenceNumber'=>$r['reference_number'],'orNumber'=>$r['or_number'],
                    'startDate'=>$r['start_date'],'expirationDate'=>$r['expiration_date'],
                    'status'=>$r['status'],'paymentMode'=>$r['payment_mode'],'remarks'=>$r['remarks'],'proofPath'=>$r['proof_path'],'proofName'=>$r['proof_name'],
                    'processedBy'=>$r['processed_by'],'convertedToReservationId'=>$r['converted_to_reservation_id']? (int)$r['converted_to_reservation_id']:null,
                    'createdAt'=>$r['created_at'],'updatedAt'=>$r['updated_at']
                ];
            }
            echo json_encode(['success'=>true,'holdingFees'=>$out]);
            exit;
        }
        if($action==='reservation_fees'){
            $officerId = isset($_GET['officerId']) ? trim((string)$_GET['officerId']) : '';
            $contractId = isset($_GET['contractId']) ? normalizeContractId($_GET['contractId']) : null;
            $where=[]; $params=[];
            if($officerId!==''){
                $st=$pdo->prepare('SELECT id FROM contracts WHERE officer_id=?'); $st->execute([$officerId]);
                $ids=array_map(fn($r)=>(int)$r['id'],$st->fetchAll());
                $inClause = $ids ? implode(',',array_map('intval',$ids)) : '-1';
                $where[]="(rf.contract_id IN ($inClause) OR rf.processed_by = ?)";
                $params[] = $officerId;
            }
            if($contractId!==null){ $where[]='rf.contract_id=?'; $params[]=$contractId; }
            $sql='SELECT rf.*, COALESCE(c.client_name, p.full_name) AS client_name,
                         COALESCE(c.property_address, p.property_address) AS property_address,
                         p.email AS prospect_email, p.cellphone_number AS prospect_phone, p.client_address AS prospect_address,
                         pu.display_label AS unit_label, pu.status AS unit_status
                  FROM reservation_fees rf
                  LEFT JOIN contracts c ON c.id=rf.contract_id
                  LEFT JOIN prospect_clients p ON p.id=rf.prospect_client_id
                  LEFT JOIN property_units pu ON pu.id=rf.property_unit_id';
            if($where) $sql.=' WHERE '.implode(' AND ',$where);
            $sql.=' ORDER BY rf.created_at DESC, rf.id DESC';
            $st=$pdo->prepare($sql); $st->execute($params);
            $rows=$st->fetchAll();
            $out=[];
            foreach($rows as $r){
                $out[]=[
                    'id'=>(int)$r['id'],
                    'contractId'=>$r['contract_id']!==null?(int)$r['contract_id']:null,
                    'prospectClientId'=>$r['prospect_client_id']!==null?(int)$r['prospect_client_id']:null,
                    'holdingFeeId'=>$r['holding_fee_id']? (int)$r['holding_fee_id']:null,
                    'clientName'=>$r['client_name'],
                    'clientEmail'=>$r['prospect_email'],'clientPhone'=>$r['prospect_phone'],'clientAddress'=>$r['prospect_address'],
                    'propertyAddress'=>$r['unit_label'] ?: $r['property_address'],'unitLabel'=>$r['unit_label'] ?: $r['property_address'],
                    'unitStatus'=>$r['unit_status'],'amount'=>(float)$r['amount'],'paymentMethod'=>$r['payment_method'],
                    'paymentDate'=>$r['payment_date'],'referenceNumber'=>$r['reference_number'],'orNumber'=>$r['or_number'],
                    'status'=>$r['status'],'remarks'=>$r['remarks'],'proofPath'=>$r['proof_path'],'proofName'=>$r['proof_name'],
                    'processedBy'=>$r['processed_by'],'createdAt'=>$r['created_at']
                ];
            }
            echo json_encode(['success'=>true,'reservationFees'=>$out]);
            exit;
        }
        if($action==='prospect_clients'){
            // New Contract → "Select Client" dropdown: everyone who registered
            // through a Holding Fee or Reservation, deduplicated.
            if ($authUser['role'] === 'clerk') {
                $st = $pdo->prepare(
                    'SELECT DISTINCT p.* FROM prospect_clients p
                     LEFT JOIN holding_fees hf ON hf.prospect_client_id = p.id
                     LEFT JOIN reservation_fees rf ON rf.prospect_client_id = p.id
                     WHERE hf.officer_id = ? OR hf.processed_by = ? OR rf.processed_by = ?
                     ORDER BY p.full_name ASC, p.id ASC'
                );
                $officerId = (string)$authUser['officerId'];
                $st->execute([$officerId, $officerId, $officerId]);
                $clients = array_map('prospect_shape', $st->fetchAll());
            } else {
                $clients = prospect_list($pdo);
            }
            echo json_encode(['success'=>true,'clients'=>$clients]);
            exit;
        }
        if($action==='prospect_client'){
            $id=(int)($_GET['id'] ?? 0);
            $row=prospect_find($pdo,$id);
            if ($row && $authUser['role'] === 'clerk') {
                $officerId = (string)$authUser['officerId'];
                $scope = $pdo->prepare(
                    'SELECT p.id FROM prospect_clients p
                     LEFT JOIN holding_fees hf ON hf.prospect_client_id = p.id
                     LEFT JOIN reservation_fees rf ON rf.prospect_client_id = p.id
                     WHERE p.id = ? AND (hf.officer_id = ? OR hf.processed_by = ? OR rf.processed_by = ?)
                     LIMIT 1'
                );
                $scope->execute([$id, $officerId, $officerId, $officerId]);
                if (!$scope->fetch()) $row = null;
            }
            if(!$row){ http_response_code(404); echo json_encode(['success'=>false,'message'=>'Client not found.']); exit; }
            echo json_encode(['success'=>true,'client'=>prospect_shape($row)]);
            exit;
        }
        if($action==='payment_history'){
            $cid = normalizeContractId($_GET['contractId'] ?? null);
            if($cid===null){ http_response_code(400); echo json_encode(['success'=>false,'message'=>'contractId is required']); exit; }
            ihc_require_contract_access($pdo, $cid, $authUser);
            $contract=fetchContract($pdo,$cid);
            if(!$contract){ http_response_code(404); echo json_encode(['success'=>false,'message'=>'Contract not found']); exit; }
            // holding_fees
            $hfSt=$pdo->prepare('SELECT * FROM holding_fees WHERE contract_id=? ORDER BY payment_date, id');
            $hfSt->execute([$cid]); $holdingFees=$hfSt->fetchAll();
            // reservation_fees
            $rfSt=$pdo->prepare('SELECT * FROM reservation_fees WHERE contract_id=? ORDER BY payment_date, id');
            $rfSt->execute([$cid]); $reservationFees=$rfSt->fetchAll();
            // payments (existing) — fold CON- prefix variants like api_client.php
            $variants=[(string)$cid,'CON-'.$cid,'IHC-'.$cid];
            $ph=implode(',',array_fill(0,count($variants),'?'));
            $paySt=$pdo->prepare("SELECT * FROM payments WHERE contract_id IN ($ph) ORDER BY date_collected, id");
            $paySt->execute($variants); $payments=$paySt->fetchAll();
            // Build unified history chronologically
            $history=[];
            foreach($holdingFees as $r){
                $history[]=['id'=>'HF-'.$r['id'],'type'=>'Holding Fee','transactionType'=>'HOLDING_FEE','date'=>$r['payment_date'],'amount'=>(float)$r['amount'],'status'=>$r['status'],'orNumber'=>$r['or_number'],'referenceNumber'=>$r['reference_number'],'paymentMethod'=>$r['payment_method'],'createdAt'=>$r['created_at']];
            }
            foreach($reservationFees as $r){
                $history[]=['id'=>'RF-'.$r['id'],'type'=>'Reservation Fee','transactionType'=>'RESERVATION_FEE','date'=>$r['payment_date'],'amount'=>(float)$r['amount'],'status'=>$r['status'],'orNumber'=>$r['or_number'],'referenceNumber'=>$r['reference_number'],'paymentMethod'=>$r['payment_method'],'createdAt'=>$r['created_at']];
            }
            foreach($payments as $r){
                $paymentType = ($r['installment_kind'] ?? '') === 'downpayment'
                    ? 'Downpayment'
                    : ((($r['installment_kind'] ?? '') === 'installment' && !empty($r['installment_no']))
                        ? 'Installment Payment #'.(int)$r['installment_no']
                        : 'Payment');
                $history[]=['id'=>'PAY-'.$r['id'],'type'=>$paymentType,'transactionType'=>'PAYMENT','date'=>$r['date_collected'],'amount'=>(float)$r['amount'],'status'=>'PAID','orNumber'=>$r['or_number'],'referenceNumber'=>$r['or_number'],'paymentMethod'=>$r['payment_method'],'remarks'=>$r['remarks'],'createdAt'=>$r['created_at']];
            }
            usort($history, fn($a,$b)=> strcmp($b['date'],$a['date']) ?: strcmp($b['createdAt'],$a['createdAt']));
            $totalPaid=array_sum(array_map(fn($h)=> in_array($h['status'],['PAID','CONVERTED']) ? $h['amount'] : 0, $history));
            // Also include unit status
            $unit=null;
            $uSt=$pdo->prepare('SELECT * FROM property_units WHERE current_contract_id=? OR display_label=? LIMIT 1');
            $uSt->execute([$cid, $contract['property_address']]);
            $uRow=$uSt->fetch(); if($uRow) $unit=['id'=>(int)$uRow['id'],'label'=>$uRow['display_label'],'status'=>$uRow['status']];

            // Build server-side computed KPIs similar to client expected
            echo json_encode(['success'=>true,'contract'=>['id'=>$cid,'client'=>$contract['client_name'],'property'=>$contract['property_address'],'unit'=>$unit],'holdingFees'=>$holdingFees,'reservationFees'=>$reservationFees,'payments'=>$payments,'history'=>$history,'totalPaid'=>round($totalPaid,2)]);
            exit;
        }
        if($action==='property_units'){
            // Full inventory for the admin Property Inventory editor.
            $q = trim((string)($_GET['q'] ?? ''));
            $status = strtoupper(trim((string)($_GET['status'] ?? '')));
            $project = trim((string)($_GET['project'] ?? ''));
            $limit = min(500, max(1, (int)($_GET['limit'] ?? 200)));
            $where=[]; $params=[];
            if($q!==''){
                $like='%'.$q.'%';
                $where[]='(display_label LIKE ? OR project LIKE ? OR phase LIKE ? OR building LIKE ? OR unit_number LIKE ?)';
                array_push($params,$like,$like,$like,$like,$like);
            }
            if(in_array($status,['AVAILABLE','ON HOLD','RESERVED','SOLD'],true)){ $where[]='status = ?'; $params[]=$status; }
            if($project!==''){ $where[]='project = ?'; $params[]=$project; }
            $sql="SELECT id,project,phase,building,unit_number,model_type,lot_area,floor_area,display_label,status,
                         current_contract_id,current_client_id,current_holding_fee_id,current_reservation_fee_id,created_at,updated_at
                  FROM property_units";
            if($where) $sql.=' WHERE '.implode(' AND ',$where);
            $sql.=' ORDER BY display_label LIMIT '.$limit;
            $st=$pdo->prepare($sql); $st->execute($params); $rows=$st->fetchAll();
            $counts=['AVAILABLE'=>0,'ON HOLD'=>0,'RESERVED'=>0,'SOLD'=>0];
            foreach($pdo->query('SELECT status, COUNT(*) AS n FROM property_units GROUP BY status') as $cr){
                $counts[$cr['status']]=(int)$cr['n'];
            }
            $projects=$pdo->query("SELECT DISTINCT project FROM property_units WHERE project IS NOT NULL AND TRIM(project) <> '' ORDER BY project")->fetchAll(PDO::FETCH_COLUMN);
            echo json_encode(['success'=>true,'units'=>array_map('property_search_shape',$rows),'counts'=>$counts,'projects'=>$projects]);
            exit;
        }
        if($action==='property_search'){
            // Typeahead for the New Contract property fields. Returns unit
            // rows whose label/project/phase/block/lot match the query so the
            // clerk dashboard can fill address <-> phase/block/lot both ways.
            $q = trim((string)($_GET['q'] ?? ''));
            $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
            if($q===''){
                $rows=$pdo->query('SELECT id,project,phase,building,unit_number,model_type,lot_area,floor_area,display_label,status,current_contract_id FROM property_units ORDER BY display_label LIMIT '.$limit)->fetchAll();
                echo json_encode(['success'=>true,'results'=>array_map('property_search_shape',$rows)]);
                exit;
            }
            $like = '%'.$q.'%';
            $st=$pdo->prepare("SELECT id,project,phase,building,unit_number,model_type,lot_area,floor_area,display_label,status,current_contract_id
                               FROM property_units
                               WHERE display_label LIKE ? OR project LIKE ? OR phase LIKE ?
                                  OR building LIKE ? OR unit_number LIKE ?
                                  OR CONCAT(building,' ',unit_number) LIKE ?
                                  OR CONCAT(building,' Lot ',unit_number) LIKE ?
                               ORDER BY (display_label LIKE ?) DESC, display_label
                               LIMIT ".$limit);
            $st->execute([$like,$like,$like,$like,$like,$like,$like,$q.'%']);
            echo json_encode(['success'=>true,'results'=>array_map('property_search_shape',$st->fetchAll())]);
            exit;
        }
        if($action==='property_resolve'){
            // Reverse lookup: exact phase/block/lot (+ optional project) -> canonical address.
            $phase=trim((string)($_GET['phase'] ?? ''));
            $block=trim((string)($_GET['block'] ?? ''));
            $lot=trim((string)($_GET['lot'] ?? ''));
            $project=trim((string)($_GET['project'] ?? ''));
            if($block==='' && $lot===''){
                echo json_encode(['success'=>true,'match'=>null]); exit;
            }
            // Compare normalized (lowercased, "block"/"lot" prefix stripped,
            // trimmed) so "1"/"Block 1"/"BLOCK 1" all resolve to the same unit.
            $norm = function(string $v, string $word): string { return strtolower(trim(preg_replace('/^\s*'.$word.'\s*/i', '', trim($v)))); };
            $where=[]; $params=[];
            if($block!==''){ $where[]='(TRIM(REPLACE(REPLACE(LOWER(building),"block",""),"lot","")) = ?)'; $params[]=$norm($block,'block'); }
            if($lot!=='')  { $where[]='(TRIM(REPLACE(REPLACE(LOWER(unit_number),"lot",""),"block","")) = ?)'; $params[]=$norm($lot,'lot'); }
            if($phase!==''){ $where[]='LOWER(TRIM(phase)) = ?'; $params[]=strtolower(trim($phase)); }
            if($project!==''){ $where[]='LOWER(TRIM(project)) = ?'; $params[]=strtolower(trim($project)); }
            $sql='SELECT id,project,phase,building,unit_number,model_type,lot_area,floor_area,display_label,status,current_contract_id FROM property_units WHERE '.implode(' AND ',$where).' ORDER BY display_label LIMIT 1';
            $st=$pdo->prepare($sql); $st->execute($params); $row=$st->fetch();
            echo json_encode(['success'=>true,'match'=>$row?property_search_shape($row):null]);
            exit;
        }
        if($action==='property_unit'){
            $unitId = isset($_GET['unitId']) ? (int)$_GET['unitId'] : null;
            $contractId = isset($_GET['contractId']) ? normalizeContractId($_GET['contractId']) : null;
            $lookupLabel = trim((string)($_GET['unitLabel'] ?? $_GET['q'] ?? ''));
            $units=[];
            if($lookupLabel !== ''){
                error_log('[property_unit lookup] '.json_encode(['input'=>$lookupLabel], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $normalizedQuery = normalizeUnitLabel($lookupLabel);
                $unitRows = $pdo->query('SELECT * FROM property_units ORDER BY display_label')->fetchAll();
                $units = matchUnitLabels($unitRows, $normalizedQuery, 'display_label');
                if(!$units && $normalizedQuery !== ''){
                    $contractRows = $pdo->query("SELECT id, property_address FROM contracts WHERE property_address IS NOT NULL AND TRIM(property_address) <> '' ORDER BY id")->fetchAll();
                    $contractMatches = matchUnitLabels($contractRows, $normalizedQuery, 'property_address');
                    foreach($contractMatches as $contractRow){
                        $matchedUnit = getOrCreateUnit($pdo, (string)$contractRow['property_address'], (int)$contractRow['id']);
                        if($matchedUnit) $units[(int)$matchedUnit['id']] = $matchedUnit;
                    }
                    $units = array_values($units);
                }
            } elseif($unitId){ $unit=getUnitById($pdo,$unitId); if($unit) $units[]=$unit; }
            elseif($contractId){
                $c=fetchContract($pdo,$contractId);
                if($c){
                    $st=$pdo->prepare('SELECT * FROM property_units WHERE current_contract_id=? OR display_label=? LIMIT 1');
                    $st->execute([$contractId,$c['property_address']]); $unit=$st->fetch() ?: null;
                    if(!$unit && $c['property_address']) $unit=getOrCreateUnit($pdo,$c['property_address'],$contractId);
                    if($unit) $units[]=$unit;
                }
            }
            if(!$units){ http_response_code(404); echo json_encode(['success'=>false,'message'=>'Property/unit not found']); exit; }
            if(count($units)>1){
                $choices = array_map(static function(array $unit): array {
                    return [
                        'id'=>(int)$unit['id'],
                        'display_label'=>(string)$unit['display_label'],
                        'status'=>(string)$unit['status'],
                        'current_contract_id'=>$unit['current_contract_id']!==null?(int)$unit['current_contract_id']:null,
                        'current_holding_fee_id'=>$unit['current_holding_fee_id']!==null?(int)$unit['current_holding_fee_id']:null,
                        'current_reservation_fee_id'=>$unit['current_reservation_fee_id']!==null?(int)$unit['current_reservation_fee_id']:null
                    ];
                }, $units);
                echo json_encode(['success'=>true,'ambiguous'=>true,'units'=>$choices]);
                exit;
            }
            $unit=$units[0];
            // History for unit
            $hf=[]; $rf=[];
            if($unit['id']){
                $st=$pdo->prepare('SELECT hf.*, COALESCE(c.client_name, hf.client_name, p.full_name) AS client_name FROM holding_fees hf LEFT JOIN contracts c ON c.id=hf.contract_id LEFT JOIN prospect_clients p ON p.id=hf.prospect_client_id WHERE hf.property_unit_id=? ORDER BY hf.payment_date DESC');
                $st->execute([$unit['id']]); $hf=$st->fetchAll();
                $st=$pdo->prepare('SELECT rf.*, COALESCE(c.client_name, p.full_name) AS client_name FROM reservation_fees rf LEFT JOIN contracts c ON c.id=rf.contract_id LEFT JOIN prospect_clients p ON p.id=rf.prospect_client_id WHERE rf.property_unit_id=? ORDER BY rf.payment_date DESC');
                $st->execute([$unit['id']]); $rf=$st->fetchAll();
            }
            echo json_encode(['success'=>true,'unit'=>$unit,'holdingFees'=>$hf,'reservationFees'=>$rf]);
            exit;
        }
        if($action==='business_rules'){
            $rows=$pdo->query('SELECT rule_key, rule_value, description, updated_at FROM business_rules')->fetchAll();
            echo json_encode(['success'=>true,'rules'=>$rows]);
            exit;
        }
        if($action==='audit_logs'){
            $cid = isset($_GET['contractId']) ? normalizeContractId($_GET['contractId']) : null;
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            if($cid!==null){
                $st=$pdo->prepare('SELECT * FROM audit_logs WHERE contract_id=? ORDER BY created_at DESC, id DESC LIMIT '.(int)$limit);
                $st->execute([$cid]); $rows=$st->fetchAll();
            } else {
                $rows=$pdo->query('SELECT * FROM audit_logs ORDER BY created_at DESC, id DESC LIMIT '.(int)$limit)->fetchAll();
            }
            echo json_encode(['success'=>true,'logs'=>$rows]);
            exit;
        }
        // Default: holding_fees list
        http_response_code(400); echo json_encode(['success'=>false,'message'=>'Unknown GET action']); exit;
    }

    // ---- POST actions ----
    if($method==='POST'){
        $action = $action ?: ($input['action'] ?? '');
        // Normalize inputs (support both camelCase from JS and snake_case)
        $get = function(array $src, ...$keys){
            foreach($keys as $k){ if(isset($src[$k]) && $src[$k]!=='' ) return $src[$k]; }
            return null;
        };

        // ---- Property Inventory mutations — inventory_admin ONLY (RBAC) ----
        // create_unit / update_unit / delete_unit back the admin Property
        // Inventory module's Add / Edit / Delete controls. The UI renders those
        // controls only for inventory_admin, and require_inventory_writer()
        // enforces the same boundary server-side: a plain admin session (viewer)
        // or any other role gets 403 here even with a hand-crafted payload.
        // Read paths (GET ?action=property_units, clerk New Contract autofill,
        // Holding/Reservation flows) remain open to all staff roles.
        if($action==='create_unit' || $action==='update_unit'){
            $isUpdate = $action==='update_unit';
            $unitId = $isUpdate ? (int)($get($input,'id','unitId','propertyUnitId') ?? 0) : 0;
            $actorId   = trim((string)($get($input,'actorId','actor_id') ?? '')) ?: null;
            $actorName = trim((string)($get($input,'actorName','actor_name') ?? '')) ?: null;
            // RBAC: add/edit is inventory_admin only (admin is view-only here).
            require_inventory_writer($pdo, $actorId, trim((string)($get($input,'actorEmail','actor_email') ?? '')) ?: null);

            $pdo->beginTransaction();
            try {
                if($isUpdate){
                    $st=$pdo->prepare('SELECT * FROM property_units WHERE id=? FOR UPDATE'); $st->execute([$unitId]); $unit=$st->fetch();
                    if(!$unit) throw new RuntimeException('Property/unit not found.');
                    // Omitted fields keep their stored value; only what the form
                    // actually sends is rewritten.
                    [$label,$project,$phase,$building,$unitNumber,$model,$lotArea,$floorArea] = property_unit_fields($input, $unit);
                    if($label===null || $label==='') throw new RuntimeException('Property address (display label) is required.');
                    $clash=$pdo->prepare('SELECT id FROM property_units WHERE display_label=? AND id<>? LIMIT 1');
                    $clash->execute([$label,$unitId]);
                    if($clash->fetch()) throw new RuntimeException('Another property already uses the address "'.$label.'".');
                    $pdo->prepare('UPDATE property_units SET display_label=?, project=?, phase=?, building=?, unit_number=?, model_type=?, lot_area=?, floor_area=? WHERE id=?')
                        ->execute([$label,$project,$phase,$building,$unitNumber,$model,$lotArea,$floorArea,$unitId]);
                    audit($pdo,'update_unit',normalizeContractId($unit['current_contract_id']),null,null,$unitId,null,null,$actorId,$actorName,
                        ['displayLabel'=>$label,'project'=>$project,'phase'=>$phase,'block'=>$building,'lot'=>$unitNumber]);
                    $pdo->commit();
                    $fresh=getUnitById($pdo,$unitId);
                    echo json_encode(['success'=>true,'message'=>'Property updated.','unit'=>$fresh?property_search_shape($fresh):null]);
                    exit;
                }
                [$label,$project,$phase,$building,$unitNumber,$model,$lotArea,$floorArea] = property_unit_fields($input);
                if($label===null || $label==='') throw new RuntimeException('Property address (display label) is required.');
                $clash=$pdo->prepare('SELECT id FROM property_units WHERE display_label=? LIMIT 1'); $clash->execute([$label]);
                if($clash->fetch()) throw new RuntimeException('A property with the address "'.$label.'" already exists. Edit it instead.');
                $pdo->prepare('INSERT INTO property_units (display_label,project,phase,building,unit_number,model_type,lot_area,floor_area,status)
                               VALUES (?,?,?,?,?,?,?,?,"AVAILABLE")')
                    ->execute([$label,$project,$phase,$building,$unitNumber,$model,$lotArea,$floorArea]);
                $newId=(int)$pdo->lastInsertId();
                audit($pdo,'create_unit',null,null,null,$newId,null,'AVAILABLE',$actorId,$actorName,
                    ['displayLabel'=>$label,'project'=>$project,'phase'=>$phase,'block'=>$building,'lot'=>$unitNumber]);
                $pdo->commit();
                $fresh=getUnitById($pdo,$newId);
                echo json_encode(['success'=>true,'message'=>'Property added to inventory.','unit'=>$fresh?property_search_shape($fresh):null]);
                exit;
            } catch(Throwable $e) {
                if($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }

        if($action==='delete_unit'){
            $unitId = (int)($get($input,'id','unitId','propertyUnitId') ?? 0);
            $actorId   = trim((string)($get($input,'actorId','actor_id') ?? '')) ?: null;
            $actorName = trim((string)($get($input,'actorName','actor_name') ?? '')) ?: null;
            // RBAC: delete is inventory_admin only (admin is view-only here).
            require_inventory_writer($pdo, $actorId, trim((string)($get($input,'actorEmail','actor_email') ?? '')) ?: null);
            if($unitId<=0) throw new RuntimeException('Property/unit not found.');

            $pdo->beginTransaction();
            try {
                $st=$pdo->prepare('SELECT * FROM property_units WHERE id=? FOR UPDATE'); $st->execute([$unitId]); $unit=$st->fetch();
                if(!$unit) throw new RuntimeException('Property/unit not found.');
                if($unit['current_contract_id']) throw new RuntimeException('This property is linked to a contract and cannot be deleted. Change its details instead.');
                $hf=$pdo->prepare('SELECT COUNT(*) FROM holding_fees WHERE property_unit_id=?'); $hf->execute([$unitId]);
                $rf=$pdo->prepare('SELECT COUNT(*) FROM reservation_fees WHERE property_unit_id=?'); $rf->execute([$unitId]);
                if((int)$hf->fetchColumn()>0 || (int)$rf->fetchColumn()>0) throw new RuntimeException('This property has holding or reservation fees and cannot be deleted. Change its details instead.');
                $pdo->prepare('DELETE FROM property_units WHERE id=?')->execute([$unitId]);
                audit($pdo,'delete_unit',null,null,null,$unitId,$unit['status'],null,$actorId,$actorName,['displayLabel'=>$unit['display_label']]);
                $pdo->commit();
                echo json_encode(['success'=>true,'message'=>'Property deleted.']);
                exit;
            } catch(Throwable $e) {
                if($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }

        if($action==='create_holding_fee' || $action==='update_holding_fee'){
            $isUpdate = $action==='update_holding_fee';
            $holdingId = $isUpdate ? (int)($get($input,'id','holdingFeeId') ?? 0) : 0;
            $existing=null;
            if($isUpdate){
                $st=$pdo->prepare('SELECT * FROM holding_fees WHERE id=?'); $st->execute([$holdingId]); $existing=$st->fetch();
                if(!$existing){ throw new RuntimeException('Holding fee not found.'); }
            }
            $contractId = normalizeContractId($get($input,'contractId','contract_id'));
            if($contractId===null && $isUpdate && $existing['contract_id']!==null) $contractId=(int)$existing['contract_id'];
            $contract=$contractId ? fetchContract($pdo,$contractId) : null;
            if($contractId && !$contract) throw new RuntimeException('Contract not found in database.');

            // Client info — REQUIRED when the fee is recorded before a contract
            // exists (New Contract → Holding Fee / Reservation flow), optional
            // extras otherwise (contract-linked fees read the client from contracts).
            $prospectRaw=$get($input,'prospectClientId','prospect_client_id');
            $prospectId=$prospectRaw!==null && $prospectRaw!=='' ? (int)$prospectRaw : null;
            if($prospectId===null && $isUpdate && $existing['prospect_client_id']!==null) $prospectId=(int)$existing['prospect_client_id'];
            $prospect=$prospectId ? prospect_find($pdo,$prospectId) : null;
            if($prospectId && !$prospect) throw new RuntimeException('Selected client record not found. Reload the client list and try again.');

            $rawEmail=$get($input,'clientEmail','client_email');
            $rawPhone=$get($input,'clientPhone','client_phone','cellphone');
            if($rawEmail!==null && $rawEmail!=='' && !filter_var(trim((string)$rawEmail),FILTER_VALIDATE_EMAIL)){
                throw new RuntimeException('Please enter a valid client email address.');
            }
            if($rawPhone!==null && $rawPhone!==''){
                $phoneDigits=preg_replace('/[\s\-().]/','',(string)$rawPhone);
                if(!preg_match('/^09\d{9}$/',$phoneDigits) && !preg_match('/^\+639\d{9}$/',$phoneDigits)){
                    throw new RuntimeException('Cellphone number must be a valid PH mobile (e.g., 0917 123 4567).');
                }
            }
            $clientName=trim((string)($get($input,'clientName','client_name') ?? ($contract['client_name'] ?? ($prospect['full_name'] ?? ''))));
            $clientEmail=trim((string)($rawEmail ?? ($contract['email'] ?? ($prospect['email'] ?? ''))));
            $clientPhone=$rawPhone!==null && $rawPhone!=='' ? trim((string)$rawPhone) : trim((string)($contract['cellphone_number'] ?? ($prospect['cellphone_number'] ?? '')));
            $clientAddress=trim((string)($get($input,'clientAddress','client_address') ?? ($contract['client_address'] ?? ($prospect['client_address'] ?? ''))));
            if(!$contract && $clientName==='') throw new RuntimeException('Client name is required.');
            $amount = $get($input,'amount');
            if($amount===null || $amount==='' || !is_numeric($amount) || (float)$amount <= 0) throw new RuntimeException('Enter a valid holding fee amount greater than zero.');
            $amount=(float)$amount;
            $methodVal = trim((string)($get($input,'paymentMethod','payment_method','method') ?? ''));
            if($methodVal==='') throw new RuntimeException('Payment method is required.');
            $paymentDate = trim((string)($get($input,'paymentDate','payment_date','dateCollected') ?? ''));
            if(!validateDateStr($paymentDate)) throw new RuntimeException('Payment date is required and must be YYYY-MM-DD.');
            $startDate = trim((string)($get($input,'startDate','start_date') ?? $paymentDate));
            if(!validateDateStr($startDate)) throw new RuntimeException('Hold start date must be YYYY-MM-DD.');
            $expDate = trim((string)($get($input,'expirationDate','expiration_date','expiration') ?? ''));
            if($expDate===''){
                $days=(int)getBusinessRule($pdo,'holding_fee.default_days','30');
                $expDate=date('Y-m-d', strtotime($startDate.' +'.$days.' days'));
            }
            if(!validateDateStr($expDate)) throw new RuntimeException('Expiration date must be YYYY-MM-DD.');
            if($expDate < $startDate) throw new RuntimeException('Expiration date cannot be earlier than the hold start date.');
            $status = strtoupper(trim((string)($get($input,'status') ?? ($isUpdate ? $existing['status'] : 'PAID'))));
            $allowed=['PENDING','PAID','EXPIRED','REFUNDED','FORFEITED','CONVERTED','CANCELLED'];
            if(!in_array($status,$allowed,true)) $status='PENDING';
            // OR / Reference handling: required when PAID, optional when PENDING (§14)
            $orNumber = trim((string)($get($input,'orNumber','or_number') ?? ''));
            $refNumber = trim((string)($get($input,'referenceNumber','reference_number') ?? ''));
            if($status==='PAID' && $orNumber==='' && $refNumber==='') throw new RuntimeException('OR / Reference number is required for paid fees.');
            $remarks = trim((string)($get($input,'remarks') ?? ''));
            $paymentMode = strtolower(trim((string)($get($input,'paymentMode','payment_mode') ?? '')));
            if(!in_array($paymentMode, ['', 'full', 'partial', 'installment'], true)) throw new RuntimeException('Invalid payment mode.');
            $paymentMode = $paymentMode !== '' ? $paymentMode : null;
            if($isUpdate && !array_key_exists('paymentMode', $input) && !array_key_exists('payment_mode', $input)){
             $paymentMode = $existing['payment_mode'] ?? null;
}
            $processedBy = trim((string)($get($input,'processedBy','processed_by','postedBy') ?? ''));
            if($processedBy==='') $processedBy=null;
            $actorName = resolveOfficerName($pdo,$processedBy);

            // Resolve / create property unit: explicit address → the fee row's own
            // unit (updates) → contract → registered client → contract placeholder.
            $unitLabelIn=trim((string)($get($input,'propertyAddress','property_address','unitLabel','unit_label','property') ?? ''));
            $unitLabel=$unitLabelIn;
            if($unitLabel==='' && $isUpdate && $existing['property_unit_id']){
                $exUnit=getUnitById($pdo,(int)$existing['property_unit_id']);
                if($exUnit) $unitLabel=(string)$exUnit['display_label'];
            }
            if($unitLabel==='' && $contract) $unitLabel=(string)($contract['property_address'] ?? '');
            if($unitLabel==='' && $prospect) $unitLabel=(string)($prospect['property_address'] ?? '');
            if($unitLabel==='' && $contractId) $unitLabel='CON-'.$contractId;
            if($unitLabel==='' && !$isUpdate) throw new RuntimeException('Property / unit is required.');
            $unit = $unitLabel!=='' ? getOrCreateUnit($pdo,$unitLabel,$contractId) : null;
            $unitId = $unit ? (int)$unit['id'] : null;

            // Pre-contract fees register (or reuse) the client row so the New
            // Contract "Select Client" dropdown can find them later. Runs before
            // the duplicate checks below so "same client" can match either identity.
            if(!$contract && !$isUpdate){
                $prospect=prospect_upsert($pdo,[
                    'fullName'=>$clientName,
                    'email'=>$clientEmail,
                    'phone'=>$clientPhone,
                    'address'=>$clientAddress,
                    'propertyAddress'=>$unitLabel,
                    'projectName'=>(string)($get($input,'projectName','project_name') ?? ''),
                    'phase'=>(string)($get($input,'phase','project_phase') ?? ''),
                    'blockNo'=>(string)($get($input,'blockNo','block_no') ?? ''),
                    'lotNo'=>(string)($get($input,'lotNo','lot_no') ?? ''),
                    'modelType'=>(string)($get($input,'modelType','model_type') ?? ''),
                    'lotArea'=>(string)($get($input,'lotArea','lot_area') ?? ''),
                    'floorArea'=>(string)($get($input,'floorArea','floor_area') ?? ''),
                    'source'=>'HOLDING',
                ]);
                $prospectId=(int)$prospect['id'];
            }

            // "Same client" identity: whichever of contract / registered client
            // applies. NULL contract_id on a pre-contract row must not match an
            // unrelated contract, so the owner clause stays inside the predicates.
            $ownerParts=[]; $ownerParams=[];
            if($contractId){ $ownerParts[]='contract_id = ?'; $ownerParams[]=$contractId; }
            if($prospectId){ $ownerParts[]='prospect_client_id = ?'; $ownerParams[]=$prospectId; }
            $ownerSql=$ownerParts ? '('.implode(' OR ',$ownerParts).')' : null;

            // Does this ON HOLD unit belong to the client we are saving for?
            $unitOwnedByClient=false;
            if($unit && $unit['status']==='ON HOLD'){
                if($contractId && $unit['current_contract_id']!==null && (int)$unit['current_contract_id']===$contractId) $unitOwnedByClient=true;
                if(!$unitOwnedByClient && $prospectId && $unit['current_holding_fee_id']){
                    $own=$pdo->prepare('SELECT prospect_client_id, contract_id FROM holding_fees WHERE id=?');
                    $own->execute([(int)$unit['current_holding_fee_id']]);
                    $ownRow=$own->fetch();
                    if($ownRow){
                        if($ownRow['prospect_client_id']!==null && (int)$ownRow['prospect_client_id']===$prospectId) $unitOwnedByClient=true;
                        elseif($contractId && $ownRow['contract_id']!==null && (int)$ownRow['contract_id']===$contractId) $unitOwnedByClient=true;
                    }
                }
            }

            // Validations §11
            if($status==='PAID' && !$isUpdate){
                // Duplicate active hold for same unit by another client
                if($unitId){
                    $dupSql="SELECT id FROM holding_fees WHERE property_unit_id=? AND status IN ('PENDING','PAID','CONVERTED')";
                    $dupParams=array_merge([$unitId],$ownerParams);
                    if($ownerSql) $dupSql.=" AND NOT $ownerSql";
                    $dup=$pdo->prepare($dupSql.' LIMIT 1');
                    $dup->execute($dupParams);
                    if($dup->fetch()) throw new RuntimeException('This unit is already on hold by another client.');
                    // Also check unit status SOLD/RESERVED
                    if(in_array($unit['status'],['SOLD','RESERVED'],true)) throw new RuntimeException('This unit is already '.strtolower($unit['status']).' and cannot be placed on hold.');
                    // If unit ON HOLD by a different client, block
                    if($unit['status']==='ON HOLD' && !$unitOwnedByClient){
                        // Check if that hold is still active
                        $ah=$pdo->prepare("SELECT id FROM holding_fees WHERE property_unit_id=? AND status='PAID' AND expiration_date >= CURDATE() LIMIT 1");
                        $ah->execute([$unitId]);
                        if($ah->fetch()) throw new RuntimeException('This unit is already reserved by another client.');
                    }
                }
            }
            // Also block a second active hold for the same client+unit.
            // `<=>` (null-safe equals) keeps the "unitless hold" rule without
            // making one NULL-unit hold block every other unit for this client.
            if(!$isUpdate && $ownerSql){
                $dup2=$pdo->prepare("SELECT id FROM holding_fees WHERE $ownerSql AND status IN ('PENDING','PAID') AND property_unit_id <=> ? LIMIT 1");
                $dup2->execute(array_merge($ownerParams,[$unitId]));
                if($dup2->fetch()) throw new RuntimeException('This client already has an active holding fee for this unit.');
            }

            [$proofPath,$proofName]=handleProofUpload();
            // If no new upload but updating, keep existing
            if($isUpdate && $proofPath===null){
                $proofPath=$existing['proof_path'];
                $proofName=$existing['proof_name'];
            }
            // Allow explicit proof removal via flag
            if($isUpdate && isset($input['removeProof']) && $input['removeProof']){
                $proofPath=null; $proofName=null;
            }

            $clientId=null;
            // Try to resolve client_accounts id by contract email
            if($contract && $contract['email']){
                $st=$pdo->prepare('SELECT id FROM client_accounts WHERE LOWER(email)=LOWER(?) LIMIT 1');
                $st->execute([$contract['email']]); $ca=$st->fetch(); if($ca) $clientId=(int)$ca['id'];
            }
            $contractIdVal=$contractId; // nullable: pre-contract fees store NULL
            $prospectIdVal=$prospectId;
            $clientNameVal=$clientName!=='' ? $clientName : (string)($existing['client_name'] ?? '');
            $propSnapshot=$unitLabel!=='' ? $unitLabel : (string)($isUpdate ? ($existing['property_address'] ?? '') : '');

            if($isUpdate){
                // Refund policy check §19
                if($status==='REFUNDED' && getBusinessRule($pdo,'holding_fee.refundable','0')!=='1'){
                    throw new RuntimeException('Holding fees are not refundable per current IHC policy (business_rules.holding_fee.refundable).');
                }
                $prevStatus=$existing['status'];
                $pdo->beginTransaction();
                try{
                    if($unitId) $pdo->prepare('SELECT status FROM property_units WHERE id=? FOR UPDATE')->execute([$unitId]);
                    $pdo->prepare('UPDATE holding_fees SET amount=?, payment_method=?, payment_date=?, reference_number=?, or_number=?, start_date=?, expiration_date=?, status=?, payment_mode=?, remarks=?, proof_path=?, proof_name=?, processed_by=?, client_name=?, property_address=?, updated_at=NOW() WHERE id=?')
                    ->execute([$amount,$methodVal,$paymentDate,$refNumber?:null,$orNumber?:null,$startDate,$expDate,$status,$paymentMode,$remarks?:null,$proofPath,$proofName,$processedBy,$clientNameVal,$propSnapshot,$holdingId]);
                    audit($pdo,'holding_fee.updated',$contractId,$holdingId,null,$unitId,$prevStatus,$status,$processedBy,$actorName,['amount'=>$amount]);
                    if($prevStatus!=='PAID' && $status==='PAID' && $unitId){
                        $pdo->prepare("UPDATE property_units SET status='ON HOLD', current_contract_id=COALESCE(?, current_contract_id), current_holding_fee_id=?, updated_at=NOW() WHERE id=?")->execute([$contractId,$holdingId,$unitId]);
                        audit($pdo,'unit.status_changed',$contractId,$holdingId,null,$unitId,'AVAILABLE','ON HOLD',$processedBy,$actorName,['reason'=>'holding paid']);
                    }
                    if(in_array($status,['CANCELLED','EXPIRED','REFUNDED','FORFEITED'],true) && $unitId){
                        $makeAvail=getBusinessRule($pdo,'holding_fee.expire_makes_available','1')==='1';
                        if($makeAvail){
                            $pdo->prepare("UPDATE property_units SET status='AVAILABLE', current_holding_fee_id=NULL, updated_at=NOW() WHERE id=? AND status='ON HOLD'")->execute([$unitId]);
                            audit($pdo,'unit.status_changed',$contractId,$holdingId,null,$unitId,'ON HOLD','AVAILABLE',$processedBy,$actorName,['reason'=>'holding '.$status]);
                        }
                    }
                    $pdo->commit();
                }catch(Throwable $e){ if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
                $st=$pdo->prepare('SELECT * FROM holding_fees WHERE id=?'); $st->execute([$holdingId]); $row=$st->fetch();
                echo json_encode(['success'=>true,'message'=>'Holding fee updated.','holdingFee'=>$row]);
                exit;
            } else {
                // Lock unit row if exists to prevent race
                $pdo->beginTransaction();
                try{
                    if($unitId) $pdo->prepare('SELECT status FROM property_units WHERE id=? FOR UPDATE')->execute([$unitId]);
                    $pdo->prepare('INSERT INTO holding_fees (contract_id,prospect_client_id,client_id,property_unit_id,client_name,property_address,amount,payment_method,payment_date,reference_number,or_number,start_date,expiration_date,status,payment_mode,remarks,proof_path,proof_name,processed_by,officer_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                         ->execute([$contractIdVal,$prospectIdVal,$clientId,$unitId,$clientNameVal,$propSnapshot,$amount,$methodVal,$paymentDate,$refNumber?:null,$orNumber?:null,$startDate,$expDate,$status,$paymentMode,$remarks?:null,$proofPath,$proofName,$processedBy,$processedBy]);
                    $newId=(int)$pdo->lastInsertId();
                    if($prospectIdVal) $pdo->prepare('UPDATE prospect_clients SET holding_fee_id=COALESCE(holding_fee_id, ?), updated_at=NOW() WHERE id=?')->execute([$newId,$prospectIdVal]);
                    audit($pdo,'holding_fee.created',$contractId,$newId,null,$unitId,null,$status,$processedBy,$actorName,['amount'=>$amount,'unit'=>$unitLabel,'prospectClientId'=>$prospectIdVal]);
                    if($status==='PAID' && $unitId){
                        $pdo->prepare("UPDATE property_units SET status='ON HOLD', current_contract_id=COALESCE(?, current_contract_id), current_holding_fee_id=?, updated_at=NOW() WHERE id=?")->execute([$contractId,$newId,$unitId]);
                        audit($pdo,'unit.status_changed',$contractId,$newId,null,$unitId,'AVAILABLE','ON HOLD',$processedBy,$actorName,['reason'=>'holding paid']);
                    }
                    $pdo->commit();
                }catch(Throwable $e){ if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
                $st=$pdo->prepare('SELECT * FROM holding_fees WHERE id=?'); $st->execute([$newId]); $row=$st->fetch();
                echo json_encode(['success'=>true,'message'=>'Holding fee recorded.','id'=>$newId,'prospectClientId'=>$prospectIdVal,'holdingFee'=>$row]);
                exit;
            }
        }

        if($action==='create_reservation_fee' || $action==='update_reservation_fee'){
            $isUpdate = $action==='update_reservation_fee';
            $resId = $isUpdate ? (int)($get($input,'id','reservationFeeId') ?? 0) : 0;
            $existing=null;
            if($isUpdate){
                $st=$pdo->prepare('SELECT * FROM reservation_fees WHERE id=?'); $st->execute([$resId]); $existing=$st->fetch();
                if(!$existing) throw new RuntimeException('Reservation fee not found.');
            }
            $contractId = normalizeContractId($get($input,'contractId','contract_id'));
            if($contractId===null && $isUpdate && $existing['contract_id']!==null) $contractId=(int)$existing['contract_id'];
            $contract=$contractId ? fetchContract($pdo,$contractId) : null;
            if($contractId && !$contract) throw new RuntimeException('Contract not found.');

            // Client info — required when the reservation is recorded before a
            // contract exists (New Contract → Reservation flow).
            $prospectRaw=$get($input,'prospectClientId','prospect_client_id');
            $prospectId=$prospectRaw!==null && $prospectRaw!=='' ? (int)$prospectRaw : null;
            if($prospectId===null && $isUpdate && $existing['prospect_client_id']!==null) $prospectId=(int)$existing['prospect_client_id'];
            $prospect=$prospectId ? prospect_find($pdo,$prospectId) : null;
            if($prospectId && !$prospect) throw new RuntimeException('Selected client record not found. Reload the client list and try again.');

            $rawEmail=$get($input,'clientEmail','client_email');
            $rawPhone=$get($input,'clientPhone','client_phone','cellphone');
            if($rawEmail!==null && $rawEmail!=='' && !filter_var(trim((string)$rawEmail),FILTER_VALIDATE_EMAIL)){
                throw new RuntimeException('Please enter a valid client email address.');
            }
            if($rawPhone!==null && $rawPhone!==''){
                $phoneDigits=preg_replace('/[\s\-().]/','',(string)$rawPhone);
                if(!preg_match('/^09\d{9}$/',$phoneDigits) && !preg_match('/^\+639\d{9}$/',$phoneDigits)){
                    throw new RuntimeException('Cellphone number must be a valid PH mobile (e.g., 0917 123 4567).');
                }
            }
            $clientName=trim((string)($get($input,'clientName','client_name') ?? ($contract['client_name'] ?? ($prospect['full_name'] ?? ''))));
            $clientEmail=trim((string)($rawEmail ?? ($contract['email'] ?? ($prospect['email'] ?? ''))));
            $clientPhone=$rawPhone!==null && $rawPhone!=='' ? trim((string)$rawPhone) : trim((string)($contract['cellphone_number'] ?? ($prospect['cellphone_number'] ?? '')));
            $clientAddress=trim((string)($get($input,'clientAddress','client_address') ?? ($contract['client_address'] ?? ($prospect['client_address'] ?? ''))));
            if(!$contract && $clientName==='') throw new RuntimeException('Client name is required.');
            $amount = $get($input,'amount');
            if($amount===null || $amount==='' || !is_numeric($amount) || (float)$amount <=0) throw new RuntimeException('Enter a valid reservation fee amount greater than zero.');
            $amount=(float)$amount;
            $methodVal=trim((string)($get($input,'paymentMethod','payment_method','method') ?? ''));
            if($methodVal==='') throw new RuntimeException('Payment method is required.');
            $paymentDate=trim((string)($get($input,'paymentDate','payment_date','dateCollected') ?? ''));
            if(!validateDateStr($paymentDate)) throw new RuntimeException('Payment date is required (YYYY-MM-DD).');
            $status=strtoupper(trim((string)($get($input,'status') ?? ($isUpdate ? $existing['status'] : 'PAID'))));
            if(!in_array($status,['PENDING','PAID','CANCELLED','REFUNDED'],true)) $status='PENDING';
            $orNumber=trim((string)($get($input,'orNumber','or_number') ?? ''));
            $refNumber=trim((string)($get($input,'referenceNumber','reference_number') ?? ''));
            if($status==='PAID' && $orNumber==='' && $refNumber==='') throw new RuntimeException('OR / Reference number is required for paid reservations.');
            $remarks=trim((string)($get($input,'remarks') ?? ''));
            $processedBy=trim((string)($get($input,'processedBy','processed_by','postedBy') ?? '')) ?: null;
            $actorName=resolveOfficerName($pdo,$processedBy);
            $unitLabel=trim((string)($get($input,'propertyAddress','property_address','unitLabel','unit_label','property') ?? ''));
            if($unitLabel==='' && $isUpdate && $existing['property_unit_id']){
                $exUnit=getUnitById($pdo,(int)$existing['property_unit_id']);
                if($exUnit) $unitLabel=(string)$exUnit['display_label'];
            }
            if($unitLabel==='' && $contract) $unitLabel=(string)($contract['property_address'] ?? '');
            if($unitLabel==='' && $prospect) $unitLabel=(string)($prospect['property_address'] ?? '');
            if($unitLabel==='' && $contractId) $unitLabel='CON-'.$contractId;
            if($unitLabel==='' && !$isUpdate) throw new RuntimeException('Property / unit is required.');
            $unit=$unitLabel!=='' ? getOrCreateUnit($pdo,$unitLabel,$contractId) : null;
            $unitId=$unit ? (int)$unit['id'] : null;
            $holdingFeeId = $get($input,'holdingFeeId','holding_fee_id');
            $holdingFeeId = $holdingFeeId!==null && $holdingFeeId!=='' ? (int)$holdingFeeId : null;

            // Pre-contract reservations register (or reuse) the client row so the
            // New Contract "Select Client" dropdown can find them later.
            if(!$contract && !$isUpdate){
                $prospect=prospect_upsert($pdo,[
                    'fullName'=>$clientName,
                    'email'=>$clientEmail,
                    'phone'=>$clientPhone,
                    'address'=>$clientAddress,
                    'propertyAddress'=>$unitLabel,
                    'projectName'=>(string)($get($input,'projectName','project_name') ?? ''),
                    'phase'=>(string)($get($input,'phase','project_phase') ?? ''),
                    'blockNo'=>(string)($get($input,'blockNo','block_no') ?? ''),
                    'lotNo'=>(string)($get($input,'lotNo','lot_no') ?? ''),
                    'modelType'=>(string)($get($input,'modelType','model_type') ?? ''),
                    'lotArea'=>(string)($get($input,'lotArea','lot_area') ?? ''),
                    'floorArea'=>(string)($get($input,'floorArea','floor_area') ?? ''),
                    'source'=>'RESERVATION',
                ]);
                $prospectId=(int)$prospect['id'];
            }

            // "Same client" identity — contract or registered client (see holding fees).
            $ownerParts=[]; $ownerParams=[];
            if($contractId){ $ownerParts[]='contract_id = ?'; $ownerParams[]=$contractId; }
            if($prospectId){ $ownerParts[]='prospect_client_id = ?'; $ownerParams[]=$prospectId; }
            $ownerSql=$ownerParts ? '('.implode(' OR ',$ownerParts).')' : null;

            // Validations §11
            if($unit && $unit['status']==='SOLD') throw new RuntimeException('This unit is already SOLD and cannot be reserved.');
            if($unitId && !$isUpdate){
                // Duplicate active reservation for same unit by different client
                $dupSql="SELECT id FROM reservation_fees WHERE property_unit_id=? AND status='PAID'";
                $dupParams=array_merge([$unitId],$ownerParams);
                if($ownerSql) $dupSql.=" AND NOT $ownerSql";
                $dup=$pdo->prepare($dupSql.' LIMIT 1'); $dup->execute($dupParams);
                if($dup->fetch()) throw new RuntimeException('This unit is already reserved by another client.');
                // Also via property_units status
                if($unit['status']==='RESERVED'){
                    $reservedByUs=false;
                    if($contractId && $unit['current_contract_id']!==null && (int)$unit['current_contract_id']===$contractId) $reservedByUs=true;
                    if(!$reservedByUs && $unit['current_reservation_fee_id']){
                        $own=$pdo->prepare('SELECT prospect_client_id, contract_id FROM reservation_fees WHERE id=?');
                        $own->execute([(int)$unit['current_reservation_fee_id']]); $ownRow=$own->fetch();
                        if($ownRow){
                            if($ownRow['prospect_client_id']!==null && $prospectId && (int)$ownRow['prospect_client_id']===$prospectId) $reservedByUs=true;
                            elseif($contractId && $ownRow['contract_id']!==null && (int)$ownRow['contract_id']===$contractId) $reservedByUs=true;
                        }
                    }
                    if(!$reservedByUs) throw new RuntimeException('This unit is already reserved by another client.');
                }
                // Check second active reservation for same client
                if($ownerSql){
                    $dup2=$pdo->prepare("SELECT id FROM reservation_fees WHERE $ownerSql AND status IN ('PENDING','PAID') LIMIT 1");
                    $dup2->execute($ownerParams); if($dup2->fetch()) throw new RuntimeException('This client already has an active reservation for this unit.');
                }
            }
            // If unit ON HOLD, verify client matches hold owner
            if($unit && $unit['status']==='ON HOLD'){
                $holdOwnedByUs=false;
                if($contractId && $unit['current_contract_id']!==null && (int)$unit['current_contract_id']===$contractId) $holdOwnedByUs=true;
                if(!$holdOwnedByUs && $unit['current_holding_fee_id']){
                    $own=$pdo->prepare('SELECT prospect_client_id, contract_id FROM holding_fees WHERE id=?');
                    $own->execute([(int)$unit['current_holding_fee_id']]); $ownRow=$own->fetch();
                    if($ownRow){
                        if($ownRow['prospect_client_id']!==null && $prospectId && (int)$ownRow['prospect_client_id']===$prospectId) $holdOwnedByUs=true;
                        elseif($contractId && $ownRow['contract_id']!==null && (int)$ownRow['contract_id']===$contractId) $holdOwnedByUs=true;
                    }
                }
                if(!$holdOwnedByUs) throw new RuntimeException('This unit is on hold by another client.');
                // Check hold not expired
                if($holdingFeeId===null){
                    // Auto-link the active holding fee for this client+unit
                    $hfSql="SELECT id, status, expiration_date FROM holding_fees WHERE property_unit_id=? AND status='PAID'";
                    $hfParams=array_merge([$unitId],$ownerParams);
                    if($ownerSql) $hfSql.=" AND $ownerSql";
                    $hfSt=$pdo->prepare($hfSql.' ORDER BY expiration_date DESC LIMIT 1');
                    $hfSt->execute($hfParams); $hf=$hfSt->fetch();
                    if($hf){
                        if($hf['expiration_date'] < date('Y-m-d')) throw new RuntimeException('The holding period for this unit has expired. Please create a new valid transaction according to IHC policy.');
                        $holdingFeeId=(int)$hf['id'];
                    }
                } else {
                    $hfSt=$pdo->prepare("SELECT * FROM holding_fees WHERE id=?"); $hfSt->execute([$holdingFeeId]); $hf=$hfSt->fetch();
                    if($hf){
                        $hfOwned = ($contractId && $hf['contract_id']!==null && (int)$hf['contract_id']===$contractId)
                                || ($prospectId && $hf['prospect_client_id']!==null && (int)$hf['prospect_client_id']===$prospectId);
                        if(!$hfOwned) throw new RuntimeException('Holding fee does not belong to this client.');
                        if($hf['expiration_date'] < date('Y-m-d') && $hf['status']==='PAID') throw new RuntimeException('The holding period for this unit has expired. Please create a new valid transaction according to IHC policy.');
                    }
                }
            }
            // If no holding at all, some business rules allow direct reservation — allow with warning audit
            [$proofPath,$proofName]=handleProofUpload();
            if($isUpdate && $proofPath===null){ $proofPath=$existing['proof_path']; $proofName=$existing['proof_name']; }
            if($isUpdate && isset($input['removeProof']) && $input['removeProof']){ $proofPath=null; $proofName=null; }
            $clientId=null;
            if($contract && $contract['email']){ $st=$pdo->prepare('SELECT id FROM client_accounts WHERE LOWER(email)=LOWER(?) LIMIT 1'); $st->execute([$contract['email']]); $ca=$st->fetch(); if($ca) $clientId=(int)$ca['id']; }

            if($status==='REFUNDED' && getBusinessRule($pdo,'reservation_fee.refundable','1')!=='1'){
                throw new RuntimeException('Reservation fees are not refundable per current IHC policy (business_rules.reservation_fee.refundable).');
            }
            // Direct reservation without hold requires explicit rule per §19
            if(!$isUpdate && $status==='PAID' && $unit && $unit['status']==='AVAILABLE' && $holdingFeeId===null){
                if(getBusinessRule($pdo,'holding_fee.allow_direct_reservation','0')!=='1'){
                    // Allow but audit warning; for now permit with warning audit — uncomment to block:
                    // throw new RuntimeException('Direct reservation without an active hold is not allowed per IHC policy.');
                    audit($pdo,'reservation_fee.direct_without_hold',$contractId,null,null,$unitId,null,'PAID',$processedBy,$actorName,['warning'=>'reserved AVAILABLE without prior ON HOLD','unit'=>$unitLabel]);
                }
            }
            if($isUpdate){
                $prevStatus=$existing['status'];
                if($status==='REFUNDED' && getBusinessRule($pdo,'reservation_fee.refundable','1')!=='1'){
                    throw new RuntimeException('Reservation fees are not refundable per current IHC policy.');
                }
                $pdo->beginTransaction();
                try{
                    if($unitId) $pdo->prepare('SELECT status FROM property_units WHERE id=? FOR UPDATE')->execute([$unitId]);
                    $pdo->prepare('UPDATE reservation_fees SET amount=?, payment_method=?, payment_date=?, reference_number=?, or_number=?, status=?, remarks=?, proof_path=?, proof_name=?, processed_by=?, updated_at=NOW() WHERE id=?')
                        ->execute([$amount,$methodVal,$paymentDate,$refNumber?:null,$orNumber?:null,$status,$remarks?:null,$proofPath,$proofName,$processedBy,$resId]);
                    audit($pdo,'reservation_fee.updated',$contractId,null,$resId,$unitId,$prevStatus,$status,$processedBy,$actorName,['amount'=>$amount]);
                    if($prevStatus!=='PAID' && $status==='PAID' && $unitId){
                        $pdo->prepare("UPDATE property_units SET status='RESERVED', current_holding_fee_id=NULL, current_contract_id=COALESCE(?, current_contract_id), current_reservation_fee_id=?, updated_at=NOW() WHERE id=?")->execute([$contractId,$resId,$unitId]);
                        audit($pdo,'unit.status_changed',$contractId,null,$resId,$unitId,'ON HOLD','RESERVED',$processedBy,$actorName,['reason'=>'reservation paid']);
                        if(getBusinessRule($pdo,'holding_fee.convert_on_reservation','1')==='1' && $holdingFeeId){
                            $pdo->prepare("UPDATE holding_fees SET status='CONVERTED', converted_to_reservation_id=?, updated_at=NOW() WHERE id=?")->execute([$resId,$holdingFeeId]);
                            audit($pdo,'holding_fee.converted',$contractId,$holdingFeeId,$resId,$unitId,'PAID','CONVERTED',$processedBy,$actorName,['reservation_id'=>$resId]);
                        }
                    }
                    $pdo->commit();
                }catch(Throwable $e){ if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
                $st=$pdo->prepare('SELECT * FROM reservation_fees WHERE id=?'); $st->execute([$resId]); $row=$st->fetch();
                echo json_encode(['success'=>true,'message'=>'Reservation fee updated.','reservationFee'=>$row]);
                exit;
            } else {
                $pdo->beginTransaction();
                try{
                    if($unitId) $pdo->prepare('SELECT status FROM property_units WHERE id=? FOR UPDATE')->execute([$unitId]);
                    $pdo->prepare('INSERT INTO reservation_fees (contract_id,prospect_client_id,property_unit_id,client_id,holding_fee_id,amount,payment_method,payment_date,reference_number,or_number,status,remarks,proof_path,proof_name,processed_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                        ->execute([$contractId,$prospectId,$unitId,$clientId,$holdingFeeId,$amount,$methodVal,$paymentDate,$refNumber?:null,$orNumber?:null,$status,$remarks?:null,$proofPath,$proofName,$processedBy]);
                    $newId=(int)$pdo->lastInsertId();
                    if($prospectId) $pdo->prepare("UPDATE prospect_clients SET reservation_fee_id=COALESCE(reservation_fee_id, ?), source='RESERVATION', updated_at=NOW() WHERE id=?")->execute([$newId,$prospectId]);
                    audit($pdo,'reservation_fee.created',$contractId,null,$newId,$unitId,null,$status,$processedBy,$actorName,['amount'=>$amount,'unit'=>$unitLabel,'prospectClientId'=>$prospectId]);
                    if($status==='PAID' && $unitId){
                        $prevUnitStatus=$unit['status'];
                        $pdo->prepare("UPDATE property_units SET status='RESERVED', current_holding_fee_id=NULL, current_contract_id=COALESCE(?, current_contract_id), current_reservation_fee_id=?, updated_at=NOW() WHERE id=?")->execute([$contractId,$newId,$unitId]);
                        audit($pdo,'unit.status_changed',$contractId,null,$newId,$unitId,$prevUnitStatus,'RESERVED',$processedBy,$actorName,['reason'=>'reservation paid']);
                        if(getBusinessRule($pdo,'holding_fee.convert_on_reservation','1')==='1' && $holdingFeeId){
                            $pdo->prepare("UPDATE holding_fees SET status='CONVERTED', converted_to_reservation_id=?, updated_at=NOW() WHERE id=?")->execute([$newId,$holdingFeeId]);
                            audit($pdo,'holding_fee.converted',$contractId,$holdingFeeId,$newId,$unitId,'PAID','CONVERTED',$processedBy,$actorName,['reservation_id'=>$newId]);
                        }
                    }
                    $pdo->commit();
                }catch(Throwable $e){ if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
                $st=$pdo->prepare('SELECT * FROM reservation_fees WHERE id=?'); $st->execute([$newId]); $row=$st->fetch();
                echo json_encode(['success'=>true,'message'=>'Reservation fee recorded.','id'=>$newId,'prospectClientId'=>$prospectId,'reservationFee'=>$row]);
                exit;
            }
        }

        if($action==='update_holding_status' || $action==='update_reservation_status'){
            $isHolding = $action==='update_holding_status';
            $id=(int)($get($input,'id','holdingFeeId','reservationFeeId') ?? 0);
            $toStatus=strtoupper(trim((string)($get($input,'status','toStatus') ?? '')));
            $processedBy=trim((string)($get($input,'processedBy','processed_by','actorId') ?? '')) ?: null;
            $actorName=resolveOfficerName($pdo,$processedBy);
            if($isHolding){
                $st=$pdo->prepare('SELECT * FROM holding_fees WHERE id=?'); $st->execute([$id]); $row=$st->fetch();
                if(!$row) throw new RuntimeException('Holding fee not found.');
                $allowed=['PENDING','PAID','EXPIRED','REFUNDED','FORFEITED','CONVERTED','CANCELLED'];
                if(!in_array($toStatus,$allowed,true)) throw new RuntimeException('Invalid holding status.');
                $from=$row['status'];
                $pdo->prepare('UPDATE holding_fees SET status=?, updated_at=NOW() WHERE id=?')->execute([$toStatus,$id]);
                audit($pdo,'holding_fee.status_changed',(int)$row['contract_id'],$id,null,$row['property_unit_id']? (int)$row['property_unit_id']:null,$from,$toStatus,$processedBy,$actorName,['reason'=>$get($input,'reason','remarks')]);
                // Unit transitions
                if($row['property_unit_id']){
                    $unitId=(int)$row['property_unit_id'];
                    if(in_array($toStatus,['EXPIRED','CANCELLED','FORFEITED','REFUNDED'],true)){
                        if(getBusinessRule($pdo,'holding_fee.expire_makes_available','1')==='1'){
                            $pdo->prepare("UPDATE property_units SET status='AVAILABLE', current_holding_fee_id=NULL, updated_at=NOW() WHERE id=? AND status='ON HOLD'")->execute([$unitId]);
                            audit($pdo,'unit.status_changed',(int)$row['contract_id'],$id,null,$unitId,'ON HOLD','AVAILABLE',$processedBy,$actorName,['reason'=>'holding '.$toStatus]);
                        }
                    }
                }
                echo json_encode(['success'=>true,'message'=>'Holding fee status updated.']);
                exit;
            } else {
                $st=$pdo->prepare('SELECT * FROM reservation_fees WHERE id=?'); $st->execute([$id]); $row=$st->fetch();
                if(!$row) throw new RuntimeException('Reservation fee not found.');
                $allowed=['PENDING','PAID','CANCELLED','REFUNDED'];
                if(!in_array($toStatus,$allowed,true)) throw new RuntimeException('Invalid reservation status.');
                $from=$row['status'];
                $pdo->prepare('UPDATE reservation_fees SET status=?, updated_at=NOW() WHERE id=?')->execute([$toStatus,$id]);
                audit($pdo,'reservation_fee.status_changed',(int)$row['contract_id'],null,$id,$row['property_unit_id']? (int)$row['property_unit_id']:null,$from,$toStatus,$processedBy,$actorName,['reason'=>$get($input,'reason','remarks')]);
                if($row['property_unit_id'] && in_array($toStatus,['CANCELLED','REFUNDED'],true)){
                    $pdo->prepare("UPDATE property_units SET status='AVAILABLE', current_reservation_fee_id=NULL, updated_at=NOW() WHERE id=? AND status='RESERVED'")->execute([(int)$row['property_unit_id']]);
                    audit($pdo,'unit.status_changed',(int)$row['contract_id'],null,$id,(int)$row['property_unit_id'],'RESERVED','AVAILABLE',$processedBy,$actorName,['reason'=>'reservation '.$toStatus]);
                }
                echo json_encode(['success'=>true,'message'=>'Reservation status updated.']);
                exit;
            }
        }

        if($action==='unit_status_update'){
            // §13 state machine — lets admins move AVAILABLE → ON HOLD → RESERVED → SOLD
            // and back to AVAILABLE (never auto-unsell a SOLD unit).
            // Access control FIRST (before the getOrCreateUnit fallback, which can write):
            // status changes are admin + inventory_admin only.
            require_inventory_role($pdo,
                trim((string)($get($input,'processedBy','processed_by','actorId') ?? '')) ?: null,
                trim((string)($get($input,'actorEmail','actor_email') ?? '')) ?: null);
            $unitId = (int)($get($input,'unitId','property_unit_id') ?? 0);
            if(!$unitId){
                $label=trim((string)($get($input,'unitLabel','propertyAddress','property_address','unit_label','property') ?? ''));
                if($label!==''){
                    $contractRef=$get($input,'contractId','contract_id');
                    $cid = $contractRef!==null && $contractRef!=='' ? normalizeContractId($contractRef) : null;
                    $u=getOrCreateUnit($pdo,$label,$cid); if($u) $unitId=(int)$u['id'];
                }
            }
            if(!$unitId) throw new RuntimeException('Unit not found. Provide unitId or unitLabel.');
            $toStatus=strtoupper(trim((string)($get($input,'status','toStatus') ?? '')));
            if(!in_array($toStatus,['AVAILABLE','ON HOLD','RESERVED','SOLD'],true)) throw new RuntimeException('Invalid unit status.');
            $processedBy=trim((string)($get($input,'processedBy','processed_by','actorId') ?? '')) ?: null;
            $actorName=resolveOfficerName($pdo,$processedBy);
            $reason=$get($input,'reason','remarks');
            $unit=getUnitById($pdo,$unitId);
            if(!$unit) throw new RuntimeException('Unit not found.');
            $fromStatus=$unit['status'];
            if($fromStatus==='SOLD' && $toStatus!=='SOLD') throw new RuntimeException('A SOLD unit cannot be reverted to '.$toStatus.' via this endpoint.');
            $contractId = $get($input,'contractId','contract_id')!==null && $get($input,'contractId','contract_id')!=='' ? normalizeContractId($get($input,'contractId','contract_id')) : ($unit['current_contract_id']? (int)$unit['current_contract_id']:null);
            $pdo->beginTransaction();
            try{
                $pdo->prepare('SELECT status FROM property_units WHERE id=? FOR UPDATE')->execute([$unitId]);
                if($toStatus==='AVAILABLE'){
                    $pdo->prepare("UPDATE property_units SET status='AVAILABLE', current_holding_fee_id=NULL, current_reservation_fee_id=NULL, updated_at=NOW() WHERE id=?")->execute([$unitId]);
                } else if($toStatus==='SOLD'){
                    $pdo->prepare("UPDATE property_units SET status='SOLD', current_holding_fee_id=NULL, current_contract_id=?, updated_at=NOW() WHERE id=?")->execute([$contractId?:$unit['current_contract_id'],$unitId]);
                } else {
                    $pdo->prepare("UPDATE property_units SET status=?, updated_at=NOW() WHERE id=?")->execute([$toStatus,$unitId]);
                }
                audit($pdo,'unit.status_changed',$contractId,null,null,$unitId,$fromStatus,$toStatus,$processedBy,$actorName,['reason'=>$reason]);
                $pdo->commit();
            }catch(Throwable $e){ if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            echo json_encode(['success'=>true,'message'=>'Unit '.$fromStatus.' → '.$toStatus.'.']);
            exit;
        }

        if($action==='expire_sweep'){
            $n=expireStaleHolds($pdo);
            echo json_encode(['success'=>true,'expired'=>$n]);
            exit;
        }
        if($action==='business_rules_update'){
            $ruleKeys=[
                'holding_fee.default_days','holding_fee.expire_makes_available','holding_fee.convert_on_reservation',
                'holding_fee.refundable','holding_fee.allow_direct_reservation','reservation_fee.refundable',
            ];
            $rules = $input['rules'] ?? $input;
            if(!is_array($rules)) throw new RuntimeException('rules object required');
            foreach($rules as $k=>$v){
                if(!is_string($k) || $k==='') continue;
                if(!in_array($k,$ruleKeys,true)) continue; // whitelist only known policy keys
                $pdo->prepare('INSERT INTO business_rules (rule_key,rule_value) VALUES (?,?) ON DUPLICATE KEY UPDATE rule_value=VALUES(rule_value)')->execute([$k,(string)$v]);
            }
            audit($pdo,'business_rules.updated',null,null,null,null,null,null, $get($input,'actorId','processedBy')?:null, $get($input,'actorName')?:null, ['rules'=>$rules]);
            echo json_encode(['success'=>true,'message'=>'Business rules updated.']);
            exit;
        }

        http_response_code(400); echo json_encode(['success'=>false,'message'=>'Unknown POST action: '.$action]); exit;
    }

    http_response_code(405); echo json_encode(['success'=>false,'message'=>'Method not allowed']);
} catch (Throwable $e){
    http_response_code($e instanceof PDOException || $e instanceof Error ? 500 : 400);
    ihc_api_error('HOLDING_RESERVATION_FAILED', 'Unable to complete the holding/reservation request.', 500, $e);
}
