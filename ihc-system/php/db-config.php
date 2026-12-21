<?php
require_once __DIR__ . '/api-error.php';
/**
 * Shared MySQL connection factory. Environment overrides keep local dev
 * defaults while allowing deployment-specific credentials without code edits:
 *   IHC_DB_DSN, IHC_DB_USER, IHC_DB_PASS
 */
function ihc_pdo(): PDO
{
    $dsn  = getenv('IHC_DB_DSN')  ?: 'mysql:host=127.0.0.1;dbname=ihc;charset=utf8mb4';
    $user = getenv('IHC_DB_USER') ?: 'root';
    $pass = ($v = getenv('IHC_DB_PASS')) !== false ? $v : '';
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function ihc_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('IHCSESSID');

    $scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $appPath = preg_replace('~/(?:php|backend)/[^/]*$~i', '', $scriptPath);
    $cookiePath = is_string($appPath) && $appPath !== '' && $appPath !== '/'
        ? rtrim($appPath, '/') . '/'
        : '/';
    $secure = isset($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $cookiePath,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        throw new RuntimeException('Unable to start the authentication session.');
    }
}

function ihc_clear_session(): void
{
    ihc_session_start();
    $_SESSION = [];

    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
    session_destroy();
}

function ihc_current_user(): ?array
{
    ihc_session_start();
    $user = $_SESSION['ihc_user'] ?? null;
    if (!is_array($user)) return null;

    $now = time();
    $startedAt = (int)($_SESSION['ihc_started_at'] ?? 0);
    $lastActivity = (int)($_SESSION['ihc_last_activity'] ?? 0);
    if ($startedAt <= 0 || $lastActivity <= 0
        || $now - $lastActivity > 8 * 60 * 60
        || $now - $startedAt > 12 * 60 * 60) {
        ihc_clear_session();
        return null;
    }

    $_SESSION['ihc_last_activity'] = $now;
    return $user;
}

function ihc_validate_session_user(PDO $pdo, array $user): ?array
{
    $role = strtolower(trim((string)($user['role'] ?? '')));
    if (in_array($role, ['admin', 'clerk', 'inventory_admin'], true)) {
        $stmt = $pdo->prepare('SELECT id, full_name, role, email, must_change_password FROM officers WHERE id = ? LIMIT 1');
        $stmt->execute([(string)($user['officerId'] ?? '')]);
        $row = $stmt->fetch();
        if (!$row) {
            ihc_clear_session();
            return null;
        }

        $currentRole = strtolower(trim((string)$row['role']));
        if (!in_array($currentRole, ['admin', 'clerk', 'inventory_admin'], true)) {
            ihc_clear_session();
            return null;
        }
        $user['role'] = $currentRole;
        $user['officerId'] = (int)$row['id'];
        $user['email'] = (string)$row['email'];
        $user['name'] = (string)$row['full_name'];
        $user['mustChangePassword'] = (int)($row['must_change_password'] ?? 0) === 1;
    } elseif ($role === 'client') {
        $stmt = $pdo->prepare('SELECT id, email, full_name FROM client_accounts WHERE id = ? LIMIT 1');
        $stmt->execute([(int)($user['clientId'] ?? 0)]);
        $row = $stmt->fetch();
        if (!$row) {
            ihc_clear_session();
            return null;
        }
        $user['clientId'] = (int)$row['id'];
        $user['email'] = (string)$row['email'];
        $user['name'] = (string)$row['full_name'];
    } else {
        ihc_clear_session();
        return null;
    }

    $_SESSION['ihc_user'] = $user;
    return $user;
}

function ihc_login_session(array $user): string
{
    ihc_session_start();
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to renew the authentication session.');
    }

    $now = time();
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION = [
        'ihc_user' => $user,
        'ihc_csrf_token' => $csrfToken,
        'ihc_started_at' => $now,
        'ihc_last_activity' => $now,
    ];
    return $csrfToken;
}

function ihc_csrf_token(): string
{
    ihc_session_start();
    if (!isset($_SESSION['ihc_csrf_token']) || !is_string($_SESSION['ihc_csrf_token'])) {
        $_SESSION['ihc_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['ihc_csrf_token'];
}

function ihc_require_csrf(): void
{
    $expected = ihc_csrf_token();
    $provided = (string)($_SERVER['HTTP_X_IHC_CSRF'] ?? '');
    if ($provided === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid or missing security token. Refresh the page and try again.']);
        exit;
    }
}

function ihc_require_auth(array $allowedRoles = []): array
{
    $user = ihc_current_user();
    if ($user === null) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Authentication is required.']);
        exit;
    }

    try {
        $user = ihc_validate_session_user(ihc_pdo(), $user);
    } catch (Throwable $e) {
        error_log('IHC auth session validation failed: ' . $e->getMessage());
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Unable to validate your session. Please try again.']);
        exit;
    }
    if ($user === null) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Authentication is required.']);
        exit;
    }

    $role = strtolower(trim((string)($user['role'] ?? '')));
    if (!empty($user['mustChangePassword'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Change your password before accessing the system.']);
        exit;
    }
    if (!in_array($role, ['admin', 'clerk', 'inventory_admin', 'client'], true)) {
        ihc_clear_session();
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Authentication is required.']);
        exit;
    }
    if ($allowedRoles && !in_array($role, $allowedRoles, true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You do not have permission to perform this action.']);
        exit;
    }

    return $user;
}

function ihc_require_contract_access(PDO $pdo, int $contractId, ?array $user = null): void
{
    $user = $user ?? ihc_require_auth();
    $role = strtolower(trim((string)($user['role'] ?? '')));
    $stmt = $pdo->prepare('SELECT id, email, officer_id FROM contracts WHERE id = ? LIMIT 1');
    $stmt->execute([$contractId]);
    $contract = $stmt->fetch();
    if (!$contract) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Contract not found.']);
        exit;
    }

    $allowed = $role === 'admin';
    if ($role === 'clerk') {
        $allowed = (string)$contract['officer_id'] === (string)($user['officerId'] ?? '');
    } elseif ($role === 'client') {
        $allowed = (int)($user['contractId'] ?? 0) === $contractId
            && strtolower(trim((string)$contract['email'])) === strtolower(trim((string)($user['email'] ?? '')));
    }

    if (!$allowed) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Contract not found.']);
        exit;
    }
}
