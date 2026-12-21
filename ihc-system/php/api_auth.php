<?php
declare(strict_types=1);
require_once __DIR__ . '/db-config.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

try {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid request body.']);
        exit;
    }

    $action = (string)($data['action'] ?? 'login');
    if ($action === 'session') {
        $user = ihc_current_user();
        if ($user !== null) $user = ihc_validate_session_user(ihc_pdo(), $user);
        if ($user !== null && !empty($user['mustChangePassword'])) {
            ihc_clear_session();
            $user = null;
        }
        if ($user === null) {
            http_response_code(401);
            echo json_encode(['success' => false, 'authenticated' => false]);
            exit;
        }
        echo json_encode([
            'success' => true,
            'authenticated' => true,
            'user' => $user,
            'csrfToken' => ihc_csrf_token(),
        ]);
        exit;
    }

    if ($action === 'logout') {
        if (ihc_current_user() !== null) ihc_require_csrf();
        ihc_clear_session();
        echo json_encode(['success' => true]);
        exit;
    }

    if (!in_array($action, ['login', ''], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown authentication action.']);
        exit;
    }

    $pdo = ihc_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']);
    exit;
}

// Self-heal: officers gained email/password_hash in migration 004. Older DBs
// may not have run it yet — add the columns on first use instead of failing.
try {
    foreach ([
        'email' => 'VARCHAR(255) NULL',
        'password_hash' => 'VARCHAR(255) NULL',
        'must_change_password' => 'TINYINT(1) NOT NULL DEFAULT 0',
        ] as $col => $def) {
        $exists = $pdo->query("SHOW COLUMNS FROM officers LIKE " . $pdo->quote($col))->fetch();
        if (!$exists) {
            $pdo->exec("ALTER TABLE officers ADD COLUMN `$col` $def");
        }
    }
} catch (Throwable $e) {
    // Non-fatal: if ALTERs are not permitted the login queries below will
    // surface the real error with a message pointing at migration 004.
}


// Brute-force protection: IP-only tracking is shared by admin, clerk, and client logins.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        subject VARCHAR(255) NOT NULL,
        failed_attempts INT NOT NULL DEFAULT 0,
        locked_until DATETIME NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (subject)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {
    // Login can still work if this optional table cannot be created.
}

function loginAttemptIp(): string
{
    // REMOTE_ADDR is the only server-observed address and cannot be spoofed
    // through browser headers such as X-Forwarded-For.
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return $ip !== '' ? $ip : 'unknown';
}

function loginAttemptSubjects(string $email): array
{
    // Deliberately IP-only: switching role portals must not bypass the lockout.
    // The email parameter is retained for backwards compatibility with callers.
    return ['ip:' . loginAttemptIp()];
}

function loginAttemptLocked(PDO $pdo, string $subject): ?int
{
    $stmt = $pdo->prepare(
        'SELECT failed_attempts,
                UNIX_TIMESTAMP(locked_until) AS locked_until_epoch,
                UNIX_TIMESTAMP(NOW()) AS server_epoch
         FROM login_attempts
         WHERE subject = ? LIMIT 1'
    );
    $stmt->execute([$subject]);
    $row = $stmt->fetch();
    if (!$row || $row['locked_until_epoch'] === null) return null;

    $lockedUntil = (int)$row['locked_until_epoch'];
    $serverTime = (int)$row['server_epoch'];
    if ($lockedUntil <= $serverTime) {
        $clear = $pdo->prepare('UPDATE login_attempts SET locked_until = NULL WHERE subject = ?');
        $clear->execute([$subject]);
        return null;
    }

    return max(1, $lockedUntil - $serverTime);
}

function loginAttemptCheck(PDO $pdo, array $subjects): ?int
{
    $remaining = null;
    foreach ($subjects as $subject) {
        $seconds = loginAttemptLocked($pdo, $subject);
        if ($seconds !== null) $remaining = $remaining === null ? $seconds : max($remaining, $seconds);
    }
    return $remaining;
}

function loginAttemptServerTime(PDO $pdo, ?array $subjects = null): array
{
    $serverTime = (int)$pdo->query('SELECT UNIX_TIMESTAMP(NOW())')->fetchColumn();
    $subjects = $subjects ?: ['ip:' . loginAttemptIp()];
    $remaining = loginAttemptCheck($pdo, $subjects);
    $lockedUntilEpoch = null;

    if ($remaining !== null) {
        foreach ($subjects as $subject) {
            $stmt = $pdo->prepare('SELECT UNIX_TIMESTAMP(locked_until) FROM login_attempts WHERE subject = ? LIMIT 1');
            $stmt->execute([$subject]);
            $epoch = (int)$stmt->fetchColumn();
            if ($epoch > 0) {
                $lockedUntilEpoch = $lockedUntilEpoch === null ? $epoch : max($lockedUntilEpoch, $epoch);
            }
        }
    }

    return [
        'serverTimeEpoch' => $serverTime,
        'lockedUntilEpoch' => $lockedUntilEpoch,
        'retryAfterSeconds' => $remaining,
    ];
}

function loginAttemptFailed(PDO $pdo, array $subjects): void
{
    foreach ($subjects as $subject) {
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT IGNORE INTO login_attempts (subject, failed_attempts, locked_until) VALUES (?, 0, NULL)');
            $insert->execute([$subject]);

            $select = $pdo->prepare(
                'SELECT failed_attempts,
                        UNIX_TIMESTAMP(locked_until) AS locked_until_epoch,
                        UNIX_TIMESTAMP(NOW()) AS server_epoch
                 FROM login_attempts
                 WHERE subject = ? LIMIT 1 FOR UPDATE'
            );
            $select->execute([$subject]);
            $row = $select->fetch();

            $failed = 1;
            if ($row) {
                $current = (int)$row['failed_attempts'];
                $lockedUntil = $row['locked_until_epoch'] !== null
                    ? (int)$row['locked_until_epoch']
                    : null;
                $serverTime = (int)$row['server_epoch'];

                if ($lockedUntil !== null && $lockedUntil > $serverTime) {
                    $failed = max(1, $current);
                } else {
                    $failed = min(100000, $current + 1);
                }
            }

            $failed = min(5, $failed);

            if ($failed === 3) {
                $lockedUntilSql = 'DATE_ADD(NOW(), INTERVAL 120 SECOND)';
            } elseif ($failed === 4) {
                $lockedUntilSql = 'DATE_ADD(NOW(), INTERVAL 180 SECOND)';
            } elseif ($failed >= 5) {
                $lockedUntilSql = 'DATE_ADD(NOW(), INTERVAL 300 SECOND)';
            } else {
                $lockedUntilSql = 'NULL';
            }

            $update = $pdo->prepare(
                'UPDATE login_attempts
                 SET failed_attempts = ?, locked_until = ' . $lockedUntilSql . '
                 WHERE subject = ?'
            );
            $update->execute([$failed, $subject]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

function loginAttemptSuccess(PDO $pdo, array $subjects): void
{
    foreach ($subjects as $subject) {
        $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE subject = ?');
        $stmt->execute([$subject]);
    }
}

try {
    // Lightweight status check for the login page. It is based on the server's
    // actual IP lockout record, so page refresh never resets or bypasses it.
    if (($data['action'] ?? '') === 'lockout_status') {
        $status = loginAttemptServerTime($pdo);
        echo json_encode([
            'success' => true,
            'locked' => $status['retryAfterSeconds'] !== null,
            'retryAfterSeconds' => $status['retryAfterSeconds'],
            'lockedUntilEpoch' => $status['lockedUntilEpoch'],
            'serverTimeEpoch' => $status['serverTimeEpoch'],
        ]);
        exit;
    }

    $email = isset($data['email']) ? trim((string)$data['email']) : '';
    $password = isset($data['password']) ? (string)$data['password'] : '';

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'A valid email address is required.']);
        exit;
    }
    if ($password === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Password is required.']);
        exit;
    }

    $emailLower = strtolower($email);
    $attemptSubjects = loginAttemptSubjects($emailLower);

    $lockedSeconds = loginAttemptCheck($pdo, $attemptSubjects);
    if ($lockedSeconds !== null) {
        $lockStatus = loginAttemptServerTime($pdo, $attemptSubjects);
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'message' => 'Too many failed login attempts.',
            'retryAfterSeconds' => $lockStatus['retryAfterSeconds'],
            'lockedUntilEpoch' => $lockStatus['lockedUntilEpoch'],
            'serverTimeEpoch' => $lockStatus['serverTimeEpoch'],
        ]);
        exit;
    }

    // --- 1) Staff accounts (admin + clerk) live in ihc.officers ---------
    $staff = null;
    try {
        $stmt = $pdo->prepare('SELECT id, full_name, role, email, password_hash, must_change_password FROM officers WHERE LOWER(email) = ? LIMIT 1');
        $stmt->execute([$emailLower]);
        $staff = $stmt->fetch();
    } catch (Throwable $e) {
        // Missing columns on a fresh DB — self-heal above should have fixed
        // this; rethrow so the outer handler reports it once.
        throw $e;
    }

    if ($staff && $staff['password_hash'] !== null && $staff['password_hash'] !== ''
        && password_verify($password, $staff['password_hash'])) {
        $role = strtolower(trim((string)$staff['role']));
        if (!in_array($role, ['admin', 'clerk', 'inventory_admin'], true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This account has no valid system role.']);
            exit;
        }
        $name = (string)$staff['full_name'];
        $user = [
            'role' => $role,
            'name' => $name,
            'email' => (string)$staff['email'],
            'avatar' => initialsOf($name, (string)$staff['email']),
            'mustChangePassword' => ((int)($staff['must_change_password'] ?? 0)) === 1,
        ];
        // Both roles originate from officers; keep the staff identity available
        // for prepared-by fields such as the database-driven SOA.
        $user['officerId'] = (int)$staff['id'];
        loginAttemptSuccess($pdo, $attemptSubjects);
        $csrfToken = ihc_login_session($user);
        echo json_encode(['success' => true, 'user' => $user, 'csrfToken' => $csrfToken]);
        exit;
    }

    // --- 2) Client portal accounts (bcrypt, migration 003) --------------
    $client = null;
    $clientTableMissing = false;
    try {
        $stmt = $pdo->prepare('SELECT id, email, full_name, password_hash FROM client_accounts WHERE LOWER(email) = ? LIMIT 1');
        $stmt->execute([$emailLower]);
        $client = $stmt->fetch();
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '42S02') { // table doesn't exist yet
            $clientTableMissing = true;
        } else {
            throw $e;
        }
    }

    if ($client && password_verify($password, $client['password_hash'])) {
        $stmt = $pdo->prepare('SELECT id, client_name FROM contracts WHERE LOWER(email) = ? ORDER BY id');
        $stmt->execute([$emailLower]);
        $contracts = $stmt->fetchAll();

        if (count($contracts) > 1) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Multiple contracts found for this email. Please contact billing for your account code.']);
            exit;
        }
        if (count($contracts) === 0) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Your portal account has no active contract yet. Please contact IHC.']);
            exit;
        }

        $contract = $contracts[0];
        $name = $client['full_name'] !== null && $client['full_name'] !== ''
            ? (string)$client['full_name'] : (string)$contract['client_name'];
        loginAttemptSuccess($pdo, $attemptSubjects);
        $user = [
            'role' => 'client',
            'name' => $name,
            'email' => (string)$client['email'],
            'avatar' => initialsOf($name, (string)$client['email']),
            'clientId' => (int)$client['id'],
            'contractId' => (int)$contract['id'],
        ];
        $csrfToken = ihc_login_session($user);
        echo json_encode(['success' => true, 'user' => $user, 'csrfToken' => $csrfToken]);
        exit;
    }

    // --- Neither credential matched: explain why, without leaking hashes ---
    loginAttemptFailed($pdo, $attemptSubjects);

    $lockedSeconds = loginAttemptCheck($pdo, $attemptSubjects);
    if ($lockedSeconds !== null) {
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'message' => 'Too many failed login attempts.',
            'retryAfterSeconds' => $lockedSeconds,
        ]);
        exit;
    }

    http_response_code(401);
    if ($staff || $client) {
        echo json_encode(['success' => false, 'message' => 'Invalid email or password. Please try again.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'No account is set up for this email yet. Please contact your IHC clerk.']);
    }
    exit;
} catch (Throwable $e) {
    ihc_api_error('LOGIN_FAILED', 'Unable to complete sign-in. Please try again.', 500, $e);
}

function initialsOf(string $name, string $email): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $initials = '';
    foreach ($parts as $p) {
        if ($p !== '') $initials .= mb_strtoupper(mb_substr($p, 0, 1));
        if (mb_strlen($initials) >= 2) break;
    }
    if ($initials === '') {
        $initials = mb_strtoupper(mb_substr($email, 0, 1));
    }
    return $initials;
}
