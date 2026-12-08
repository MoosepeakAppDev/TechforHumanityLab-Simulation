<?php
// Change signals for fast polling.
//
// Browsers ask public/api/changes.php "has anything I care about changed?"
// every few seconds. Answering that must be nearly free, so it never touches
// MySQL: each scope ("u12" = user 12's notifications and messages, "c-state"
// = the State chat channel, "i40" = incident 40's thread, "g" = everything)
// is a tiny file under storage/changes whose content changes whenever
// something in that scope happens. The browser only does a full fetch when a
// scope it watches has a new value.
//
// These are hints, not data: a missed or extra bump only delays or repeats a
// fetch, and pages also do a slow safety fetch.

function changeSignalDir(): ?string {
    static $dir = false;
    if ($dir !== false) {
        return $dir;
    }
    $path = defined('CHANGE_SIGNAL_PATH') ? (string)CHANGE_SIGNAL_PATH : dirname(__DIR__) . '/storage/changes';
    if ($path === '') {
        return $dir = null;
    }
    if (!is_dir($path)) {
        @mkdir($path, 0700, true);
    }
    return $dir = (is_dir($path) && is_writable($path) ? $path : null);
}

function changeScopeIsValid(string $scope): bool {
    return (bool)preg_match('/^(g|u\d+|i\d+|c-[a-z0-9_]+)$/', $scope);
}

function userChangeScope(int $userId): string {
    return 'u' . $userId;
}

function chatChangeScope(string $channel, ?int $injectId = null): string {
    if ($injectId !== null && $injectId > 0) {
        return 'i' . $injectId;
    }
    return 'c-' . preg_replace('/[^a-z0-9_]/', '', strtolower($channel));
}

/** Mark the scopes as changed. Safe to call from anywhere; never throws. */
function bumpChangeScopes(array $scopes): void {
    $dir = changeSignalDir();
    if ($dir === null) {
        return;
    }
    foreach (array_unique($scopes) as $scope) {
        $scope = (string)$scope;
        if (!changeScopeIsValid($scope)) {
            continue;
        }
        // Write-then-rename so a reader never sees a half-written value.
        $value = sprintf('%.6F', microtime(true)) . '-' . bin2hex(random_bytes(4));
        $tmp = $dir . '/.' . $scope . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $value) !== false) {
            if (!@rename($tmp, $dir . '/' . $scope)) {
                @unlink($tmp);
            }
        }
    }
}

function bumpUserChanges(array $userIds): void {
    bumpChangeScopes(array_map(static fn($id) => userChangeScope((int)$id), $userIds));
}

/** scope => short version string ('0' when nothing has happened yet). */
function changeScopeVersions(array $scopes): array {
    $dir = changeSignalDir();
    $versions = [];
    foreach ($scopes as $scope) {
        $scope = (string)$scope;
        if (!changeScopeIsValid($scope)) {
            continue;
        }
        $raw = $dir !== null ? @file_get_contents($dir . '/' . $scope) : false;
        $versions[$scope] = $raw === false || $raw === '' ? '0' : substr(md5($raw), 0, 8);
    }
    return $versions;
}

/**
 * The scopes a signed-in user watches: everything-changed, their own inbox,
 * and each chat channel they can read. Stored in the session so the change
 * check can answer without a database connection.
 */
function userChangeScopes(PDO $pdo, array $user): array {
    $scopes = ['g', userChangeScope((int)$user['id'])];
    foreach (userChatChannels($pdo, $user) as $channel) {
        $scopes[] = chatChangeScope($channel);
    }
    return $scopes;
}

/** Remember the user's scopes in the (open) session. */
function storeUserChangeScopes(PDO $pdo, array $user): array {
    $scopes = userChangeScopes($pdo, $user);
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['change_scopes'] = $scopes;
    }
    return $scopes;
}

/** The scopes stored in this session plus its watched incident threads (null if none stored yet). */
function sessionChangeScopes(): ?array {
    $scopes = $_SESSION['change_scopes'] ?? null;
    if (!is_array($scopes) || empty($_SESSION['user']['id']) || !in_array(userChangeScope((int)$_SESSION['user']['id']), $scopes, true)) {
        return null;
    }
    foreach ((array)($_SESSION['incident_threads'] ?? []) as $injectId) {
        $scopes[] = chatChangeScope('incident', (int)$injectId);
    }
    return $scopes;
}

/** Let this session watch an incident thread it has opened (last 10 kept). */
function watchIncidentThread(int $injectId): void {
    if (session_status() !== PHP_SESSION_ACTIVE || $injectId <= 0) {
        return;
    }
    $threads = array_values(array_diff((array)($_SESSION['incident_threads'] ?? []), [$injectId]));
    $threads[] = $injectId;
    $_SESSION['incident_threads'] = array_slice($threads, -10);
}
