<?php
declare(strict_types=1);
require_once __DIR__ . '/db-config.php';

// Clerk-side "Set portal password" handler — creates or updates a client
// login account (ihc.client_accounts) for an email that already owns a
// contract. This provisions contracts enrolled before the New Contract form
// started creating accounts automatically, and lets a clerk re-issue a
// password. Same upsert + bcrypt rules as backend/db.php; verification
// happens at login in php/api_client.php (?action=lookup).
// Clerk-side only and unauthenticated like the rest of this system.

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success'=>false,'message'=>'Only POST requests are allowed.']);
    exit;
}

try {
    $pdo = ihc_pdo();

    $data = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($data)) throw new RuntimeException('Invalid JSON request.');

    $email = trim((string)($data['email'] ?? ''));
    $password = (string)($data['password'] ?? '');
    $hasRequestId = array_key_exists('requestId', $data);
    $requestId = $hasRequestId ? (int)$data['requestId'] : 0;
    $actorId = trim((string)($data['actorId'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Please enter a valid email address.');
    if ($password === '') throw new RuntimeException('Client Portal Password is required.');
    if (strlen($password) < 8) throw new RuntimeException('Portal password must be at least 8 characters.');
    if (!preg_match('/[A-Z]/', $password)) throw new RuntimeException('Portal password must include at least one uppercase letter.');
    if (!preg_match('/[a-z]/', $password)) throw new RuntimeException('Portal password must include at least one lowercase letter.');
    if (preg_match_all('/\d/', $password) < 2) throw new RuntimeException('Portal password must include at least 2 digits.');
    if ($hasRequestId && $requestId <= 0) throw new RuntimeException('Invalid password request.');

    // Same self-healing DDL as backend/db.php — kept in both places because
    // neither file is a shared include in this codebase.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS client_accounts (
            id INT NOT NULL AUTO_INCREMENT,
            email VARCHAR(255) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(255) NOT NULL,
            cellphone_number VARCHAR(50) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_client_accounts_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );

    if ($requestId > 0) {
        $pdo->beginTransaction();
        $roleStmt = $pdo->prepare('SELECT role FROM officers WHERE id = ? LIMIT 1');
        $roleStmt->execute([$actorId]);
        $roleRow = $roleStmt->fetch();
        if (!$roleRow || strtolower(trim((string)$roleRow['role'])) !== 'clerk') {
            throw new RuntimeException('Clerk access required to complete a client password request.');
        }

        $requestStmt = $pdo->prepare(
            "SELECT id FROM password_reset_requests
             WHERE id = ? AND account_type = 'client' AND status = 'pending' AND LOWER(email) = LOWER(?)
             LIMIT 1 FOR UPDATE"
        );
        $requestStmt->execute([$requestId, $email]);
        if (!$requestStmt->fetch()) {
            throw new RuntimeException('This password request is no longer pending or does not match the client.');
        }
    }

    // An account can only be provisioned for an email the system already
    // knows. Request-driven updates are limited to the acting clerk's clients.
    $contractSql = 'SELECT client_name, cellphone_number FROM contracts WHERE LOWER(email) = LOWER(?)';
    $contractParams = [$email];
    if ($requestId > 0) {
        $contractSql .= ' AND officer_id = ?';
        $contractParams[] = $actorId;
    }
    $contractSql .= ' ORDER BY id DESC LIMIT 1';
    $stmt = $pdo->prepare($contractSql);
    $stmt->execute($contractParams);
    $contract = $stmt->fetch();
    if (!$contract) throw new RuntimeException(
        $requestId > 0 ? 'No assigned contract is registered for this client.' : 'No contract is registered for this email address.'
    );

    $acctStmt = $pdo->prepare(
        'INSERT INTO client_accounts (email, password_hash, full_name, cellphone_number)
         VALUES (:email, :password_hash, :full_name, :cellphone_number)
         ON DUPLICATE KEY UPDATE
            password_hash = VALUES(password_hash),
            full_name = VALUES(full_name),
            cellphone_number = VALUES(cellphone_number)'
    );
    $acctStmt->execute([
        ':email'=>$email,
        ':password_hash'=>password_hash($password, PASSWORD_DEFAULT),
        ':full_name'=>(string)$contract['client_name'],
        ':cellphone_number'=>(string)$contract['cellphone_number']
    ]);
    if ($requestId > 0) {
        $resolved = $pdo->prepare(
            "UPDATE password_reset_requests
             SET status = 'completed', resolved_at = NOW(), resolved_by = ?
             WHERE id = ? AND status = 'pending'"
        );
        $resolved->execute([$actorId, $requestId]);
        if ($resolved->rowCount() !== 1) throw new RuntimeException('The password request could not be marked completed.');
        $pdo->commit();
    }
    // MySQL row count for INSERT ... ON DUPLICATE KEY UPDATE:
    // 1 = account created, 2 = existing account updated, 0 = updated but unchanged.
    $acctRows = $acctStmt->rowCount();
    $accountAction = $acctRows === 1 ? 'created' : ($acctRows === 0 ? 'unchanged' : 'updated');

    echo json_encode([
        'success'=>true,
        'message'=>($accountAction === 'created'
            ? 'Portal account created for ' . $email . ' — hand the password to the buyer.'
            : 'Portal password updated for ' . $email . '.')
            . ($requestId > 0 ? ' Password request moved to history.' : ''),
        'accountAction'=>$accountAction
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
}
?>
