<?php
declare(strict_types=1);
ob_start();
ini_set('display_errors', '0');
require_once __DIR__ . '/db-config.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function out(array $p, int $code = 200): void { if (ob_get_length()) ob_clean(); http_response_code($code); echo json_encode($p); exit; }

try {
    $pdo = ihc_pdo();
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        account_type VARCHAR(10) NOT NULL,
        account_name VARCHAR(255) NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL,
        resolved_by VARCHAR(64) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Staff only (admin + clerk): flag that forces a password change at next sign-in.
    foreach (['officers'] as $t) {
        try {
            if (!$pdo->query("SHOW COLUMNS FROM `$t` LIKE 'must_change_password'")->fetch()) {
                $pdo->exec("ALTER TABLE `$t` ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0");
            }
        } catch (Throwable $e) { /* table may not exist yet */ }
    }
} catch (Throwable $e) {
    out(['success' => false, 'message' => 'Database error: ' . $e->getMessage()], 500);
}

function findAccount(PDO $pdo, string $emailLower): ?array {
    foreach (['staff' => 'officers'] as $type => $table) {
        try {
            $s = $pdo->prepare("SELECT id, full_name, password_hash FROM `$table` WHERE LOWER(email) = ? LIMIT 1");
            $s->execute([$emailLower]);
            $r = $s->fetch();
            if ($r) return ['type' => $type, 'table' => $table, 'id' => (int)$r['id'], 'name' => (string)$r['full_name'], 'hash' => (string)$r['password_hash']];
        } catch (Throwable $e) { /* skip missing table */ }
    }
    return null;
}
function findClientAccount(PDO $pdo, string $emailLower): ?array {
    try {
        $s = $pdo->prepare('SELECT id, full_name FROM client_accounts WHERE LOWER(email) = ? LIMIT 1');
        $s->execute([$emailLower]);
        $r = $s->fetch();
        if ($r) return ['type' => 'client', 'table' => 'client_accounts', 'id' => (int)$r['id'], 'name' => (string)$r['full_name']];
    } catch (PDOException $e) {
        if ((string)$e->getCode() !== '42S02') throw $e;
    }
    return null;
}
function setPassword(PDO $pdo, array $acct, string $hash, int $must): void {
    $pdo->prepare("UPDATE `{$acct['table']}` SET password_hash = ?, must_change_password = ? WHERE id = ?")
        ->execute([$hash, $must, $acct['id']]);
}
function requireAdmin(PDO $pdo, $actorId): void {
    $s = $pdo->prepare('SELECT role FROM officers WHERE id = ? LIMIT 1');
    $s->execute([(string)$actorId]);
    $r = $s->fetch();
    if (!$r || strtolower(trim((string)$r['role'])) !== 'admin') out(['success' => false, 'message' => 'Admin access required.'], 403);
}
function requireClerkOrAdmin(PDO $pdo, $actorId): string {
    $s = $pdo->prepare('SELECT role FROM officers WHERE id = ? LIMIT 1');
    $s->execute([(string)$actorId]);
    $r = $s->fetch();
    $role = $r ? strtolower(trim((string)$r['role'])) : '';
    if (!in_array($role, ['clerk', 'admin'], true)) {
        out(['success' => false, 'message' => 'Clerk access required.'], 403);
    }
    return $role;
}
function assignedClientEmails(PDO $pdo, string $role, string $actorId): ?array {
    if ($role !== 'clerk') return null;
    $assignedEmails = [];
    $assigned = $pdo->prepare(
        "SELECT DISTINCT LOWER(email) AS email FROM contracts
         WHERE officer_id = ? AND email IS NOT NULL AND TRIM(email) <> ''"
    );
    $assigned->execute([$actorId]);
    foreach ($assigned->fetchAll(PDO::FETCH_COLUMN) as $email) {
        $assignedEmails[(string)$email] = true;
    }
    return $assignedEmails;
}

$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) $in = [];
$action = (string)($_GET['action'] ?? $in['action'] ?? '');

try {
    // --- Public: staff member or client asks for a reset --------------
    if ($action === 'request_reset') {
        $email = strtolower(trim((string)($in['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(['success' => false, 'message' => 'Enter a valid email address.'], 400);
        $accounts = array_filter([findAccount($pdo, $email), findClientAccount($pdo, $email)]);
        foreach ($accounts as $acct) {
            $dup = $pdo->prepare("SELECT id FROM password_reset_requests WHERE LOWER(email) = ? AND account_type = ? AND status = 'pending' LIMIT 1");
            $dup->execute([$email, $acct['type']]);
            if (!$dup->fetch()) {
                $pdo->prepare('INSERT INTO password_reset_requests (email, account_type, account_name) VALUES (?, ?, ?)')
                    ->execute([$email, $acct['type'], $acct['name']]);
            }
        }
        // Same answer whether or not the account exists.
        out(['success' => true, 'message' => 'If that email belongs to an account, its password reset request has been sent for review.']);
    }

    // --- Clerk: pending client reset requests for assigned accounts ----
    if ($action === 'list_client_requests') {
        $actorId = (string)($_GET['actorId'] ?? '');
        $role = requireClerkOrAdmin($pdo, $actorId);
        $assignedEmails = assignedClientEmails($pdo, $role, $actorId);

        $rows = $pdo->query(
            "SELECT id, email, account_name, requested_at
             FROM password_reset_requests
             WHERE account_type = 'client' AND status = 'pending'
             ORDER BY requested_at DESC, id DESC"
        )->fetchAll();
        $requests = [];
        foreach ($rows as $r) {
            if ($assignedEmails !== null && !isset($assignedEmails[strtolower((string)$r['email'])])) continue;
            $requests[] = [
                'id' => (int)$r['id'],
                'email' => (string)$r['email'],
                'name' => (string)($r['account_name'] ?? ''),
                'requestedAt' => (string)$r['requested_at'],
                'status' => 'pending',
            ];
        }
        out(['success' => true, 'requests' => $requests]);
    }

    // --- Clerk: resolved client reset request history -----------------
    if ($action === 'list_client_history') {
        $actorId = (string)($_GET['actorId'] ?? '');
        $role = requireClerkOrAdmin($pdo, $actorId);
        $assignedEmails = assignedClientEmails($pdo, $role, $actorId);
        $rows = $pdo->query(
            "SELECT id, email, account_name, requested_at, status, resolved_at
             FROM password_reset_requests
             WHERE account_type = 'client' AND status <> 'pending'
             ORDER BY COALESCE(resolved_at, requested_at) DESC, id DESC"
        )->fetchAll();
        $history = [];
        foreach ($rows as $r) {
            if ($assignedEmails !== null && !isset($assignedEmails[strtolower((string)$r['email'])])) continue;
            $history[] = [
                'id' => (int)$r['id'],
                'email' => (string)$r['email'],
                'name' => (string)($r['account_name'] ?? ''),
                'requestedAt' => (string)$r['requested_at'],
                'status' => (string)$r['status'],
                'resolvedAt' => (string)($r['resolved_at'] ?? ''),
            ];
        }
        out(['success' => true, 'history' => $history]);
    }

    // --- Admin: list pending requests ---------------------------------
    if ($action === 'list_requests') {
        requireAdmin($pdo, $_GET['actorId'] ?? '');
        $rows = $pdo->query("SELECT r.id, r.email, r.account_type, r.account_name, r.requested_at, o.role
                     FROM password_reset_requests r
                     LEFT JOIN officers o ON LOWER(o.email) = LOWER(r.email)
                     WHERE r.account_type = 'staff' AND r.status = 'pending' ORDER BY r.id")->fetchAll();
        out(['success' => true, 'requests' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'email' => $r['email'], 'type' => $r['account_type'],
            'name' => $r['account_name'], 'role' => $r['role'], 'requestedAt' => $r['requested_at'],
        ], $rows)]);
    }

    // --- Admin: approve (temporary password) or reject ----------------
    if ($action === 'resolve_request') {
        $actorId = $in['actorId'] ?? '';
        requireAdmin($pdo, $actorId);
        $id = (int)($in['id'] ?? 0);
        $decision = (string)($in['decision'] ?? '');
        $s = $pdo->prepare("SELECT * FROM password_reset_requests WHERE id = ? AND status = 'pending' LIMIT 1");
        $s->execute([$id]);
        $req = $s->fetch();
        if (!$req) out(['success' => false, 'message' => 'Request not found or already handled.'], 404);
        if ((string)$req['account_type'] !== 'staff') {
            out(['success' => false, 'message' => 'This request is not a staff password reset.'], 403);
        }

        if ($decision === 'reject') {
            $pdo->prepare("UPDATE password_reset_requests SET status = 'rejected', resolved_at = NOW(), resolved_by = ? WHERE id = ?")
                ->execute([(string)$actorId, $id]);
            out(['success' => true, 'message' => 'Request rejected.']);
        }
        if ($decision !== 'approve') out(['success' => false, 'message' => 'Invalid decision.'], 400);

        $acct = findAccount($pdo, strtolower((string)$req['email']));
        if (!$acct) out(['success' => false, 'message' => 'The account no longer exists.'], 404);

        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $temp = '';
        for ($i = 0; $i < 10; $i++) $temp .= $alphabet[random_int(0, strlen($alphabet) - 1)];

        $pdo->beginTransaction();
        setPassword($pdo, $acct, password_hash($temp, PASSWORD_DEFAULT), 1);
        $pdo->prepare("UPDATE password_reset_requests SET status = 'approved', resolved_at = NOW(), resolved_by = ? WHERE id = ?")
            ->execute([(string)$actorId, $id]);
        $pdo->commit();
        out(['success' => true, 'message' => 'Temporary password generated.', 'tempPassword' => $temp, 'name' => $acct['name'], 'email' => $req['email']]);
    }

    // --- Public: staff member replaces the temporary password ---------
    if ($action === 'change_password') {
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $current = (string)($in['currentPassword'] ?? '');
        $new = (string)($in['newPassword'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(['success' => false, 'message' => 'Enter a valid account email.'], 400);
        if ($current === '') out(['success' => false, 'message' => 'Enter your current password.'], 400);
        if (strlen($new) < 8) out(['success' => false, 'message' => 'New password must be at least 8 characters.'], 400);
        if ($new === $current) out(['success' => false, 'message' => 'New password must be different from your current password.'], 400);
        $acct = findAccount($pdo, $email);
        if (!$acct || $acct['hash'] === '' || !password_verify($current, $acct['hash'])) {
            out(['success' => false, 'message' => 'Current password is incorrect.'], 401);
        }
        setPassword($pdo, $acct, password_hash($new, PASSWORD_DEFAULT), 0);
        out(['success' => true, 'message' => 'Password changed.']);
    }

    out(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    out(['success' => false, 'message' => 'Request failed: ' . $e->getMessage()], 500);
}