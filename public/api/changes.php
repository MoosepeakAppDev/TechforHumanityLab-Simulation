<?php
// Fast change check, polled every few seconds by one tab per browser
// (assets/app.js). Answers "which of my scopes changed?" without a database
// connection: the session is read without locking or extending it, and the
// scope versions come from storage/changes (includes/changes.php).
//
// GET -> {"v": {"g": "…", "u12": "…", "c-all": "…", …}}
//        {"stale": true}     the session has no scope list yet: do a full fetch
//        {"disabled": true}  change signals are unavailable: use slow polling
//        401 when signed out
define('APP_SESSION_READ_ONLY', true);
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/changes.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['user']['id'])) {
    http_response_code(401);
    echo '{"error":"signed_out"}';
    exit;
}
if (changeSignalDir() === null) {
    echo '{"disabled":true}';
    exit;
}
$scopes = sessionChangeScopes();
if ($scopes === null) {
    echo '{"stale":true}';
    exit;
}
echo json_encode(['v' => changeScopeVersions($scopes)], JSON_UNESCAPED_SLASHES);
