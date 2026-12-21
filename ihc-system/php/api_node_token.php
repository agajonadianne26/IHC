<?php
declare(strict_types=1);
require_once __DIR__ . '/db-config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST required.']);
    exit;
}

$user = ihc_require_auth(['admin', 'clerk']);
ihc_require_csrf();
$secret = (string)(getenv('IHC_NODE_AUTH_SECRET') ?: '');
if (strlen($secret) < 32) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Reminder service authentication is not configured.']);
    exit;
}

$now = time();
$payload = [
    'role' => (string)$user['role'],
    'officerId' => (string)($user['officerId'] ?? ''),
    'iat' => $now,
    'exp' => $now + 300,
];
$encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$body = $encode(json_encode($payload, JSON_UNESCAPED_SLASHES));
$signature = $encode(hash_hmac('sha256', $body, $secret, true));
echo json_encode(['success' => true, 'token' => $body . '.' . $signature, 'expiresAt' => $payload['exp']]);
