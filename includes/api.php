<?php
// Shared bootstrap for JSON endpoints under public/api/. Endpoints never
// redirect: they answer 401/403 with JSON so page scripts can react (e.g. keep
// a draft locally and ask the user to sign in again) without losing work.
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/url.php';
require_once __DIR__ . '/security.php';

function apiJson(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

/** Returns [PDO, user]. Answers 401 JSON when the session is gone. */
function apiBootstrap(): array {
    $pdo = getDb();
    $auth = new Auth($pdo);
    $user = $auth->currentUser();
    if ($user === null) {
        apiJson(['error' => 'signed_out', 'message' => 'Your session has ended. Sign in again to keep saving.'], 401);
    }
    return [$pdo, $user];
}

/**
 * CSRF check for JSON posts. Requires the custom X-Requested-With header (which
 * cross-site forms cannot send without a CORS preflight we never allow) plus
 * the session token. On a stale token the current one is returned so the page
 * can retry; a cross-site attacker cannot read this response.
 */
function apiVerifyCsrf(): void {
    $token = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $header = (string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
    if ($header === '' || $token === '' || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        apiJson(['error' => 'csrf', 'csrf' => $header !== '' ? csrfToken() : null], 403);
    }
}

/** Release the session lock early so polling never blocks other tabs' requests. */
function apiReleaseSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}
