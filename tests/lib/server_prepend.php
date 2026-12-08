<?php
// Loaded via auto_prepend_file by the test web server (see tests/lib/harness.php).
// Points the app at the throwaway test database before any config is read.
$testDbName = getenv('SIM_TEST_DB_NAME');
if ($testDbName) {
    define('SIM_TEST_MODE', true);
    define('DB_NAME', $testDbName);
    define('DB_HOST', getenv('SIM_TEST_DB_HOST') ?: 'localhost');
    define('DB_USER', getenv('SIM_TEST_DB_USER') ?: 'root');
    define('DB_PASS', getenv('SIM_TEST_DB_PASS') ?: '');
    define('BASE_URL', '/');
    define('APP_DEBUG', true);
    define('SESSION_SAVE_PATH', getenv('SIM_TEST_SESSION_DIR') ?: sys_get_temp_dir());
    define('CHANGE_SIGNAL_PATH', getenv('SIM_TEST_CHANGES_DIR') ?: sys_get_temp_dir() . '/simtest-changes');
    if (getenv('SIM_TEST_SESSION_IDLE')) {
        define('SESSION_IDLE_TIMEOUT', (int)getenv('SIM_TEST_SESSION_IDLE'));
    }
}
