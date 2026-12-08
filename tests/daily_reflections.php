<?php
// Run with: php tests/daily_reflections.php
// Exercise the actual page handlers and database helpers using SQLite. Translate
// MySQL upserts only; navigation, authentication and activity logging are fixtures.
ob_start();
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/url.php';

class TestDb extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $query = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $query);
        $query = str_replace('CURDATE()', "DATE('now')", $query);
        $query = str_replace('ON DUPLICATE KEY UPDATE noticed = VALUES(noticed), updated_at = NOW()', 'ON CONFLICT(user_id, reflection_day) DO UPDATE SET noticed = excluded.noticed, updated_at = CURRENT_TIMESTAMP', $query);
        return parent::prepare($query, $options);
    }
}
$testDb = new TestDb('sqlite::memory:');
$testDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$testDb->exec("CREATE TABLE simulation_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT);
    INSERT INTO simulation_settings VALUES ('current_day', '1'), ('simulation_state', 'active');
    CREATE TABLE student_reflections (id INTEGER PRIMARY KEY, user_id INTEGER, student_name TEXT, reflection_day INTEGER, noticed TEXT, information_used TEXT, would_do_differently TEXT, self_assessment TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, UNIQUE(user_id, reflection_day));
    CREATE TABLE student_task_events (user_id INTEGER, event_type TEXT, simulation_day INTEGER, UNIQUE(user_id, event_type, simulation_day));
    CREATE TABLE activity_events (event_type TEXT, title TEXT, body TEXT, actor_name TEXT, actor_role TEXT, related_url TEXT);
    CREATE TABLE submission_deadlines (id INTEGER PRIMARY KEY, title TEXT, due_day INTEGER, due_time TEXT, is_active INTEGER);
    INSERT INTO submission_deadlines VALUES (1, 'After Action Report (AAR)', 5, NULL, 1);
    CREATE TABLE simulation_positions (id INTEGER PRIMARY KEY, name TEXT UNIQUE, is_active INTEGER DEFAULT 1);
    INSERT INTO simulation_positions (name) VALUES ('Coordinator');
    CREATE TABLE role_sector_overrides (position TEXT, sector_channel TEXT);
    CREATE TABLE news_items (id INTEGER, headline TEXT, release_day INTEGER, source_date TEXT, published_at TEXT);
    CREATE TABLE map_injects (id INTEGER, title TEXT, location TEXT, release_day INTEGER, is_cleared INTEGER, created_at TEXT);
    CREATE TABLE chat_messages (user_id INTEGER, created_at TEXT);
    CREATE TABLE reports (id INTEGER PRIMARY KEY, title TEXT, body TEXT, status TEXT, user_id INTEGER, submitted_by_name TEXT, collaborated_roles TEXT, submitter_role TEXT, submitter_position TEXT, submitter_sector TEXT, deadline_id INTEGER, deadline_label TEXT, report_day INTEGER, is_late INTEGER, platform_feedback TEXT, report_type TEXT, submission_token TEXT UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT);
    CREATE TABLE report_news_links (report_id INTEGER, news_id INTEGER);
    CREATE TABLE report_inject_links (report_id INTEGER, inject_id INTEGER);
    CREATE TABLE autosave_drafts (id INTEGER PRIMARY KEY, user_id INTEGER, draft_key TEXT, payload TEXT, updated_at TEXT, UNIQUE(user_id, draft_key));
    CREATE TABLE users (id INTEGER PRIMARY KEY, full_name TEXT, position TEXT, role TEXT, is_suspended INTEGER DEFAULT 0);
    CREATE TABLE user_positions (user_id INTEGER, position TEXT, PRIMARY KEY (user_id, position));
    CREATE TABLE report_coordination (report_id INTEGER, participant_user_id INTEGER, logged_by_user_id INTEGER, note TEXT, created_at TEXT, PRIMARY KEY (report_id, participant_user_id));
    CREATE TABLE point_events (id INTEGER PRIMARY KEY, user_id INTEGER, event_type TEXT, points INTEGER, related_id INTEGER, award_key TEXT, created_at TEXT, UNIQUE (user_id, award_key));
    CREATE TABLE report_collaborators (report_id INTEGER, user_id INTEGER, position TEXT, source TEXT DEFAULT 'position', added_by_user_id INTEGER, notified_at TEXT, created_at TEXT, PRIMARY KEY (report_id, user_id));");
define('SIMULATION_POSITIONS', ['Coordinator']);
define('CHAT_CHANNELS', ['all' => 'General']);
function defaultChatChannelForPosition($position) { return 'all'; }
class Auth {
    public function __construct($pdo) {}
    public function requireRole($roles) { return ['id' => 7, 'full_name' => 'Student', 'role' => 'student', 'position' => 'Coordinator']; }
    public function getRoles() { return ['student' => 'Student']; }
}
function renderTopNav($user, $pdo) {}
function csrfField() { return '<input type="hidden" name="csrf_token" value="test">'; }
function verifyCsrfToken() {
    if (($_POST['csrf_token'] ?? '') !== 'test') { throw new RuntimeException('Invalid CSRF token'); }
}
function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
function setDay(int $day, string $state = 'active'): void {
    global $testDb;
    $testDb->prepare("UPDATE simulation_settings SET setting_value = ? WHERE setting_key = 'current_day'")->execute([$day]);
    $testDb->prepare("UPDATE simulation_settings SET setting_value = ? WHERE setting_key = 'simulation_state'")->execute([$state]);
}
function page(string $name, array $get = [], array $post = []): string {
    global $testDb;
    $_GET = $get;
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    http_response_code(200);
    $source = file_get_contents(__DIR__ . '/../public/' . $name);
    $source = preg_replace('/^session_start\(\);|^require(?:_once)? .*;$/m', '', $source);
    $source = str_replace('$pdo = getDb();', '$pdo = $testDb;', $source);
    ob_start();
    eval('?>' . $source);
    return ob_get_clean();
}

// Every simulation day gets one response, with updates replacing that day's text.
for ($day = 1; $day <= 5; $day++) {
    setDay($day);
    $html = page('reflection.php');
    check(substr_count($html, dailyReflectionPrompt()) === 1, 'Exactly one daily prompt');
    check(str_contains($html, 'Day ' . $day . ' Reflection'), 'Current day label');
    page('reflection.php', [], ['reflection_day' => $day, 'response' => 'First response', 'csrf_token' => 'test']);
    page('reflection.php', [], ['reflection_day' => $day, 'response' => '<script>updated</script>', 'csrf_token' => 'test']);
    check(dailyReflectionForDay($testDb, 7, $day)['noticed'] === '<script>updated</script>', 'Response updated');
    check(str_contains(page('reflection.php'), '&lt;script&gt;updated&lt;/script&gt;'), 'Response escaped');
}
check((int)$testDb->query('SELECT COUNT(*) FROM student_reflections')->fetchColumn() === 5, 'One record per day');
check((int)$testDb->query('SELECT COUNT(*) FROM student_task_events')->fetchColumn() === 5, 'Completion is per day');
check(dailyReflectionForDay($testDb, 8, 5) === null, 'Student ownership');

foreach ([1, 6] as $wrongDay) {
    $html = page('reflection.php', ['day' => $wrongDay]);
    check(http_response_code() === 403 && !str_contains($html, '<textarea'), 'Other days cannot be opened');
    page('reflection.php', [], ['reflection_day' => $wrongDay, 'response' => 'Stale submission', 'csrf_token' => 'test']);
    check(http_response_code() === 403, 'Stale form rejected');
}
foreach (['not_started', 'paused', 'complete'] as $state) {
    setDay(5, $state);
    check(!str_contains(page('reflection.php'), '<textarea'), 'Closed state hides prompt');
    page('reflection.php', [], ['reflection_day' => 5, 'response' => 'Blocked', 'csrf_token' => 'test']);
    check(dailyReflectionForDay($testDb, 7, 5)['noticed'] === '<script>updated</script>', 'Closed state prevents writes');
}
setDay(5);
page('reflection.php', [], ['reflection_day' => 5, 'response' => ' ', 'csrf_token' => 'test']);
check(dailyReflectionForDay($testDb, 7, 5)['noticed'] === '<script>updated</script>', 'Empty response rejected');
try {
    page('reflection.php', [], ['reflection_day' => 5, 'response' => 'Bad CSRF']);
    throw new RuntimeException('CSRF validation was skipped');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'Invalid CSRF token', 'CSRF enforced');
    ob_end_clean();
}

setDay(4);
check(!str_contains(page('submit_report.php', ['aar' => 1]), '<textarea'), 'AAR unavailable before Day 5');
setDay(5);
$aar = page('submit_report.php', ['aar' => 1]);
foreach (afterActionReportQuestions() as $question) {
    check(str_contains($aar, htmlspecialchars($question)), 'AAR includes every assessment question');
}
page('submit_report.php', [], ['aar' => 1, 'title' => 'My AAR', 'body' => 'Detailed assessment', 'save_mode' => 'draft', 'csrf_token' => 'test']);
$saved = $testDb->query('SELECT * FROM reports')->fetch();
check($saved['report_type'] === 'aar' && $saved['deadline_id'] === 1 && $saved['status'] === 'draft', 'AAR draft retains type and final deadline');
check(str_contains(page('submit_report.php'), 'Describe the incident'), 'Incident reports still available');
// Render the dashboard's assignment cards for each day, including completion.
$dashboard = file_get_contents(__DIR__ . '/../public/home.php');
$start = strpos($dashboard, "\n" . '            <?php if ($showDailyReflection): ?>');
$end = strpos($dashboard, '            <?php foreach ($todayNews', $start);
$cards = substr($dashboard, $start, $end - $start);
for ($currentDay = 1; $currentDay <= 5; $currentDay++) {
    $showDailyReflection = true;
    $showAar = $currentDay === 5;
    $dailyReflection = null;
    $aarSubmitted = false;
    $aarUrl = '/submit_report.php?aar=1';
    ob_start();
    eval('?>' . $cards);
    $html = ob_get_clean();
    check(substr_count($html, dailyReflectionPrompt()) === 1, 'Dashboard shows one current-day prompt');
    check(str_contains($html, 'After Action Report (AAR)') === ($currentDay === 5), 'AAR card is due on Day 5');
}
$checklist = page('student_tasks.php');
check(str_contains($checklist, 'Day 5 Reflection'), 'Checklist includes today’s reflection');
check(str_contains($checklist, 'After Action Report (AAR)'), 'Checklist includes final AAR');
check(!str_contains($checklist, 'Submit Day 5 Report'), 'Daily report task removed');
ob_end_clean();
echo "Daily reflection and AAR regression checks passed.\n";
