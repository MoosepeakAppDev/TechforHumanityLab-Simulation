<?php
if (file_exists(__DIR__ . '/installed_config.php')) {
    require __DIR__ . '/installed_config.php';
}

if (!defined('APP_NAME')) define('APP_NAME', 'Simulation Platform');
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', 'simulation_platform');
if (!defined('DB_USER')) define('DB_USER', 'sim_user');
if (!defined('DB_PASS')) define('DB_PASS', 'sim_password');
if (!defined('BASE_URL')) define('BASE_URL', '/');
if (!defined('APP_DEBUG')) define('APP_DEBUG', false);
if (!defined('ALLOW_DEMO_SEED')) define('ALLOW_DEMO_SEED', false);
// Calendar day used for the once-per-day login/attendance point.
if (!defined('ATTENDANCE_TIMEZONE')) define('ATTENDANCE_TIMEZONE', 'America/New_York');
if (!defined('CHAT_CHANNELS')) define('CHAT_CHANNELS', [
    'all' => 'General Simulation',
    'local_city' => 'Local / City',
    'state' => 'State',
    'federal' => 'Federal',
    'private_sector' => 'Private Sector',
    'red_team_ops' => 'Red Team Only',
]);

ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('display_startup_errors', APP_DEBUG ? '1' : '0');
error_reporting(E_ALL);

require_once __DIR__ . '/security.php';

$currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
if (PHP_SAPI !== 'cli' && $currentScript !== 'install.php' && !defined('SIM_TEST_MODE')) {
    $installed = file_exists(dirname(__DIR__) . '/.installed') && file_exists(__DIR__ . '/installed_config.php');
    if (!$installed) {
        $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
        if ($scriptDir === '.' || $scriptDir === '/' || $scriptDir === '\\') {
            $scriptDir = '';
        }
        if (basename($scriptDir) === 'public') {
            $scriptDir = dirname($scriptDir);
        }
        $installUrl = ($scriptDir && $scriptDir !== '/' ? rtrim($scriptDir, '/') : '') . '/install.php';
        header('Location: ' . $installUrl);
        exit;
    }
}

if (!defined('SIMULATION_POSITIONS')) define('SIMULATION_POSITIONS', [
    'Amazon CEO',
    'Apple CEO',
    'AT&T CEO',
    'Bank of America CEO',
    'CEO of Metro North',
    'City CFO',
    'City Sanitation Manager',
    'Comcast CEO',
    'ConEdison CEO / National Grid',
    'Consumer Affairs Department',
    'Department of Buildings',
    'Department of Citywide Administrative Services',
    'Department of Corrections',
    'Department of Design and Construction',
    'NYC Department of Environmental Protection',
    'Department of Health and Mental Hygiene',
    'Department of Information Technology and Telecommunications',
    'Department of Parks and Recreation',
    'US Department of Transportation',
    'US Department of Treasury',
    'DHS Secretary',
    'Director of NJ Transit',
    'EMS',
    'FBI Senior Agent',
    'FEMA Administrator',
    'Chief, Fire Department of New York',
    'Gas Company CEO',
    'CEO of NYC Health + Hospitals',
    'Housing Preservation and Development',
    'Mayor',
    'Metro Transit Authority',
    'Microsoft CEO',
    'NY National Guard Commander',
    'NJ Governor',
    'NOAA Administrator',
    'NY Governor',
    'Office of the City Medical Examiner',
    'Police Chief NYPD',
    'Ports Authority Manager',
    'POTUS',
    'Press Secretary Federal',
    'Press Secretary Local',
    'Press Secretary State',
    'Schools Chancellor',
    'Secretary of Defense',
    'Secretary of State',
    'NY State Police Chief',
    'NY State / NYC Local Emergency Manager',
    'T Mobile CEO',
    'US-CERT / ICS-CERT Lead',
    'Verizon CEO',
    'Water Company CEO',
    'Wells Fargo CEO',
    'Red Team 1',
    'Red Team 2',
    'Red Team 3',
    'Red Team 4',
    'Director of Administration for Children\'s Services',
    'Chief Climate Policy Advisor (NYC Office of the Mayor)',
    'Director, Office of Food Policy (NYC Office of the Mayor)',
    'Director, NYC Cyber Command',
    'Director, Office of Resiliency (NYC Office of the Mayor)',
    'Director, Office for People with Disabilities (NYC Office of the Mayor)',
    'NY Senator',
    'NJ Senator',
    'NJ Congressman / woman',
    'NY Congressman / woman',
    'President and CEO NY Chamber of Commerce',
]);

if (!function_exists('defaultChatChannelForPosition')) {
    function defaultChatChannelForPosition(string $position): string {
        $position = strtolower($position);

        $federalTerms = ['potus', 'us department', 'dhs', 'fbi', 'fema', 'noaa', 'secretary of defense', 'secretary of state', 'us-cert', 'ics-cert'];
        foreach ($federalTerms as $term) {
            if (strpos($position, $term) !== false) {
                return 'federal';
            }
        }

        $stateTerms = ['ny governor', 'nj governor', 'ny national guard', 'nj transit', 'ny state', 'state police', 'ny senator', 'nj senator', 'congressman', 'congresswoman', 'congressman / woman'];
        foreach ($stateTerms as $term) {
            if (strpos($position, $term) !== false) {
                return 'state';
            }
        }

        $privateTerms = ['amazon', 'apple', 'at&t', 'bank of america', 'comcast', 'conedison', 'national grid', 'gas company', 'microsoft', 't mobile', 'verizon', 'water company', 'wells fargo', 'chamber of commerce'];
        foreach ($privateTerms as $term) {
            if (strpos($position, $term) !== false) {
                return 'private_sector';
            }
        }

        return 'local_city';
    }
}

if (!function_exists('canAccessChatChannel')) {
    function canAccessChatChannel(array $user, string $channel): bool {
        if ($channel === 'all') {
            return true;
        }
        if ($channel === 'red_team_ops') {
            return in_array($user['role'] ?? '', ['admin', 'red_team'], true);
        }
        if (in_array($user['role'] ?? '', ['admin', 'red_team'], true)) {
            return true;
        }

        return defaultChatChannelForPosition((string)($user['position'] ?? '')) === $channel;
    }
}
