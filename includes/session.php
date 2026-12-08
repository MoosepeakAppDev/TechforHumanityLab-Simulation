<?php
// Central session bootstrap. Every page includes this instead of calling
// session_start() directly so that lifetime, storage and cookie settings are
// identical everywhere.
//
// Why: with PHP defaults, sessions are garbage-collected after 24 minutes of
// inactivity, and on Debian/Ubuntu a cron job deletes them from the shared
// save path using the *system* php.ini lifetime regardless of ini_set(). That
// caused the "unexpected logouts" reported during class. Sessions now live in
// an app-owned directory with an explicit idle timeout, and the cookie expiry
// is refreshed on every request so an open tab never silently expires.

if (is_file(__DIR__ . '/installed_config.php')) {
    require_once __DIR__ . '/installed_config.php';
}

if (!function_exists('appSessionIdleTimeout')) {
    function appSessionIdleTimeout(): int {
        return defined('SESSION_IDLE_TIMEOUT') ? max(60, (int)SESSION_IDLE_TIMEOUT) : 8 * 3600;
    }

    function appSessionSavePath(): ?string {
        $path = defined('SESSION_SAVE_PATH') ? (string)SESSION_SAVE_PATH : dirname(__DIR__) . '/storage/sessions';
        if ($path === '') {
            return null;
        }
        if (!is_dir($path)) {
            @mkdir($path, 0700, true);
        }
        return is_dir($path) && is_writable($path) ? $path : null;
    }

    function appSessionIsHttps(): bool {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    /**
     * $readOnly: read the session and release it immediately, without
     * extending the idle timer or the cookie. Used by the fast change check
     * (public/api/changes.php), which polls every few seconds and must neither
     * hold the session lock nor count as activity.
     */
    function startAppSession(bool $readOnly = false): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            $_SESSION = $_SESSION ?? [];
            return;
        }

        $lifetime = appSessionIdleTimeout();
        ini_set('session.gc_maxlifetime', (string)$lifetime);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        $savePath = appSessionSavePath();
        if ($savePath !== null) {
            session_save_path($savePath);
            // Our own directory is not cleaned by the OS cron job, so let PHP GC it.
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '200');
        }

        $basePath = function_exists('appBasePath') ? appBasePath() : '';
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => $basePath === '' ? '/' : $basePath . '/',
            'secure' => appSessionIsHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if ($readOnly) {
            session_start(['read_and_close' => true]);
            if (!empty($_SESSION['user']) && time() - (int)($_SESSION['_last_activity'] ?? 0) > $lifetime) {
                $_SESSION = ['_expired' => 1];
            }
            return;
        }
        session_start();

        $now = time();
        $lastActivity = (int)($_SESSION['_last_activity'] ?? $now);
        if (!empty($_SESSION['user']) && $now - $lastActivity > $lifetime) {
            // Idle too long: keep the draft-safe behaviour (autosave stores drafts
            // server-side) and require a fresh sign-in.
            $_SESSION = ['_expired' => 1];
            session_regenerate_id(true);
        }
        $_SESSION['_last_activity'] = $now;

        // Slide the cookie expiry forward so active users are never logged out
        // mid-session. Session ID is unchanged, so other open tabs are unaffected.
        if (!headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), session_id(), [
                'expires' => $now + $lifetime,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
    }

    /**
     * Per-form one-time tokens. The old code kept a single nonce per session
     * and rotated it after every post, so a second open tab always failed with
     * "already submitted". Each rendered form now gets its own token; any
     * issued, unused token is accepted exactly once.
     */
    function issueFormNonce(string $scope): string {
        $nonce = bin2hex(random_bytes(12));
        $_SESSION['form_nonces'][$scope][$nonce] = time();
        // Keep the most recent 40 per scope (one per open tab is plenty).
        if (count($_SESSION['form_nonces'][$scope]) > 40) {
            $_SESSION['form_nonces'][$scope] = array_slice($_SESSION['form_nonces'][$scope], -40, null, true);
        }
        return $nonce;
    }

    function consumeFormNonce(string $scope, string $nonce): bool {
        if ($nonce === '' || empty($_SESSION['form_nonces'][$scope][$nonce])) {
            return false;
        }
        unset($_SESSION['form_nonces'][$scope][$nonce]);
        return true;
    }
}

startAppSession(defined('APP_SESSION_READ_ONLY') && APP_SESSION_READ_ONLY);
