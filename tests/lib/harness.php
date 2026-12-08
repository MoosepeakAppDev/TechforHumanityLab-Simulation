<?php
// End-to-end test harness.
//
// Each test file gets a fresh, throwaway MySQL database (created from the
// installer's core schema plus every migration) and its own PHP built-in web
// server pointed at it. Tests then drive the real pages over HTTP with
// per-user cookie jars, so sessions, CSRF tokens, redirects and SQL all run
// exactly as in production.
//
// Requirements: a local MySQL server and the curl extension. Configure with
//   SIM_TEST_DB_HOST (default localhost), SIM_TEST_DB_USER (default root),
//   SIM_TEST_DB_PASS (default empty).
// The participant database configured in includes/installed_config.php is
// never opened.

declare(strict_types=1);

set_error_handler(static function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false; // suppressed with @
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

const TEST_PASSWORD = 'password1234';

final class TestEnv {
    public static PDO $pdo;
    public static string $dbName = '';
    public static int $port = 0;
    public static string $root = '';
    public static string $tmp = '';
    /** @var resource|null */
    private static $server = null;
    private static int $passed = 0;

    public static function boot(array $serverEnv = []): void {
        self::$root = dirname(__DIR__, 2);
        self::$tmp = sys_get_temp_dir() . '/simtest-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir(self::$tmp . '/sessions', 0700, true);
        mkdir(self::$tmp . '/changes', 0700, true);
        self::$dbName = 'simtest_' . getmypid() . '_' . bin2hex(random_bytes(3));

        $host = getenv('SIM_TEST_DB_HOST') ?: 'localhost';
        $user = getenv('SIM_TEST_DB_USER') ?: 'root';
        $pass = getenv('SIM_TEST_DB_PASS') ?: '';
        $admin = new PDO('mysql:host=' . $host . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec('CREATE DATABASE `' . self::$dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        register_shutdown_function([self::class, 'shutdown']);

        define('SIM_TEST_MODE', true);
        define('DB_NAME', self::$dbName);
        define('DB_HOST', $host);
        define('DB_USER', $user);
        define('DB_PASS', $pass);
        define('BASE_URL', '/');
        define('CHANGE_SIGNAL_PATH', self::$tmp . '/changes');
        require_once self::$root . '/includes/config.php';
        require_once self::$root . '/includes/schema.php';
        require_once self::$root . '/includes/db.php';
        require_once self::$root . '/includes/url.php';

        $pdo = new PDO('mysql:host=' . $host . ';dbname=' . self::$dbName . ';charset=utf8mb4', $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        createCoreTables($pdo);
        self::$pdo = getDb(); // runs ensureDatabaseSchema() + all migrations
        setSimulationSetting(self::$pdo, 'simulation_state', 'active');

        self::$port = self::freePort();
        $env = array_merge(getenv(), [
            'SIM_TEST_DB_NAME' => self::$dbName,
            'SIM_TEST_DB_HOST' => $host,
            'SIM_TEST_DB_USER' => $user,
            'SIM_TEST_DB_PASS' => $pass,
            'SIM_TEST_SESSION_DIR' => self::$tmp . '/sessions',
            'SIM_TEST_CHANGES_DIR' => self::$tmp . '/changes',
        ], $serverEnv);
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', self::$root,
            '-d', 'auto_prepend_file=' . __DIR__ . '/server_prepend.php',
            '-d', 'display_errors=1', '-d', 'error_reporting=' . E_ALL];
        self::$server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', self::$tmp . '/server.log', 'a'], 2 => ['file', self::$tmp . '/server.log', 'a']], $pipes, self::$root, $env);
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', self::$port);
            if ($socket) {
                fclose($socket);
                return;
            }
            usleep(50000);
        }
        throw new RuntimeException('Test web server did not start');
    }

    public static function shutdown(): void {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$dbName !== '') {
            try {
                self::$pdo->exec('DROP DATABASE IF EXISTS `' . self::$dbName . '`');
            } catch (Throwable $e) {
            }
            self::$dbName = '';
        }
        if (self::$tmp !== '' && is_dir(self::$tmp) && !getenv('SIM_TEST_KEEP_TMP')) {
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir(self::$tmp);
            self::$tmp = '';
        }
    }

    private static function freePort(): int {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int)substr($name, strrpos($name, ':') + 1);
    }

    public static function serverLog(): string {
        return (string)@file_get_contents(self::$tmp . '/server.log');
    }

    /** Fails the test if the web server logged any PHP warning, notice or error. */
    public static function assertCleanServerLog(): void {
        $log = self::serverLog();
        if (preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)[^\n]*/', $log, $m)) {
            throw new RuntimeException('Server logged: ' . $m[0]);
        }
    }

    public static function user(string $name, string $role = 'student', string $position = 'Mayor', array $extra = []): array {
        static $hash = null;
        $hash ??= password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]);
        $email = strtolower(preg_replace('/[^a-z0-9]+/i', '.', $name)) . '@test.local';
        $suffix = 1;
        while ((int)self::scalar('SELECT COUNT(*) FROM users WHERE email = ?', [$email]) > 0) {
            $email = strtolower(preg_replace('/[^a-z0-9]+/i', '.', $name)) . '.' . (++$suffix) . '@test.local';
        }
        $stmt = self::$pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$name, $email, $hash, $role, $position]);
        $id = (int)self::$pdo->lastInsertId();
        foreach ($extra as $column => $value) {
            self::$pdo->prepare("UPDATE users SET `$column` = ? WHERE id = ?")->execute([$value, $id]);
        }
        return ['id' => $id, 'full_name' => $name, 'email' => $email, 'role' => $role, 'position' => $position];
    }

    public static function inject(string $title, array $fields = []): int {
        $row = array_merge(['title' => $title, 'description' => $title . ' description', 'location' => 'New York, NY', 'latitude' => 40.71, 'longitude' => -74.0, 'release_day' => 1], $fields);
        $columns = array_keys($row);
        $stmt = self::$pdo->prepare('INSERT INTO map_injects (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
        $stmt->execute(array_values($row));
        return (int)self::$pdo->lastInsertId();
    }

    public static function scalar(string $sql, array $params = []) {
        $stmt = self::$pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    public static function rows(string $sql, array $params = []): array {
        $stmt = self::$pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function pass(string $message): void {
        self::$passed++;
    }

    public static function passed(): int {
        return self::$passed;
    }
}

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $message);
    }
    TestEnv::pass($message);
}

function done(string $suite): void {
    TestEnv::assertCleanServerLog();
    echo $suite . ': ' . TestEnv::passed() . " checks passed.\n";
}

final class Browser {
    private string $jar;
    public string $body = '';
    public int $status = 0;
    public ?string $location = null;
    public array $headers = [];

    public function __construct() {
        $this->jar = tempnam(TestEnv::$tmp, 'jar');
    }

    /** A second tab shares cookies (same browser profile) but has its own page state. */
    public function newTab(): Browser {
        $tab = new Browser();
        $tab->jar = $this->jar;
        return $tab;
    }

    public function request(string $method, string $path, array $data = [], array $headers = []): string {
        $url = 'http://127.0.0.1:' . TestEnv::$port . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }
        $this->body = (string)curl_exec($ch);
        $this->status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->location = $responseHeaders['location'] ?? null;
        $this->headers = $responseHeaders;
        return $this->body;
    }

    public function get(string $path): string {
        return $this->request('GET', $path);
    }

    /** Follows a redirect chain (GET only). */
    public function follow(int $max = 5): string {
        while ($this->location && $max-- > 0) {
            $this->get(preg_replace('#^https?://[^/]+#', '', $this->location));
        }
        return $this->body;
    }

    public function post(string $path, array $data, bool $withCsrf = true): string {
        if ($withCsrf && !isset($data['csrf_token'])) {
            $data['csrf_token'] = $this->csrf();
        }
        return $this->request('POST', $path, $data);
    }

    public function json(string $method, string $path, array $data = []): array {
        if ($method === 'POST' && !isset($data['csrf_token'])) {
            $data['csrf_token'] = $this->csrf();
        }
        $this->request($method, $path, $data, ['Accept: application/json', 'X-Requested-With: fetch']);
        $decoded = json_decode($this->body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Expected JSON from ' . $path . ' (' . $this->status . '): ' . substr($this->body, 0, 300));
        }
        return $decoded;
    }

    public function field(string $name, ?string $html = null): string {
        $html ??= $this->body;
        if (preg_match('/name="' . preg_quote($name, '/') . '"[^>]*value="([^"]*)"/', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES);
        }
        if (preg_match('/value="([^"]*)"[^>]*name="' . preg_quote($name, '/') . '"/', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES);
        }
        return '';
    }

    public function csrf(): string {
        $token = $this->field('csrf_token');
        if ($token === '') {
            $saved = [$this->body, $this->status, $this->location];
            $this->get('public/profile.php');
            $token = $this->field('csrf_token');
            if ($token === '') {
                $this->get('public/login.php');
                $token = $this->field('csrf_token');
            }
            [$this->body, $this->status, $this->location] = $saved;
        }
        return $token;
    }

    public function login(array|string $user, string $password = TEST_PASSWORD): Browser {
        $email = is_array($user) ? $user['email'] : $user;
        $this->get('public/login.php');
        $this->post('public/login.php', ['form_action' => 'login', 'email' => $email, 'password' => $password]);
        if ($this->status !== 302) {
            throw new RuntimeException('Login failed for ' . $email . ': ' . $this->status);
        }
        return $this;
    }

    public function contains(string $needle): bool {
        return str_contains($this->body, $needle);
    }
}
