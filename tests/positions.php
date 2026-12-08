<?php
// Run: php tests/positions.php. Exercise catalog migration, real handlers, and
// transactional behavior with SQLite; translate MySQL DDL/upserts at the boundary.
ob_start();
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
class PositionTestDb extends PDO {
    private function translate(string $query): string {
        $query = str_replace(['INT AUTO_INCREMENT PRIMARY KEY', 'INSERT IGNORE INTO', 'ON DUPLICATE KEY UPDATE'], ['INTEGER PRIMARY KEY AUTOINCREMENT', 'INSERT OR IGNORE INTO', 'ON CONFLICT DO UPDATE SET'], $query);
        return preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', $query);
    }
    public function exec(string $statement): int|false { return parent::exec($this->translate($statement)); }
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare($this->translate($query), $options); }
}
function checkPosition(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function rejectsPosition(callable $action, string $message): void {
    try { $action(); } catch (RuntimeException $e) { return; }
    throw new RuntimeException($message);
}
$pdo = new PositionTestDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE simulation_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT);
    CREATE TABLE users (id INTEGER PRIMARY KEY, position TEXT, full_name TEXT DEFAULT 'Participant', email TEXT DEFAULT 'user@example.com', role TEXT DEFAULT 'student', force_password_change INTEGER DEFAULT 0, is_suspended INTEGER DEFAULT 0);
    INSERT INTO users (id, position) VALUES (1, 'Legacy custom position');
    CREATE TABLE role_sector_overrides (position TEXT PRIMARY KEY, sector_channel TEXT, updated_by_user_id INTEGER, updated_by_name TEXT);
    CREATE TABLE reports (submitter_position TEXT, submitter_sector TEXT, collaborated_roles TEXT);
    CREATE TABLE activity_events (event_type TEXT, title TEXT, body TEXT, actor_name TEXT, actor_role TEXT, related_url TEXT);
    CREATE TABLE audit_log (id INTEGER PRIMARY KEY, event_type TEXT, title TEXT, body TEXT, actor_user_id INTEGER, actor_name TEXT, actor_role TEXT, related_url TEXT, previous_hash TEXT, entry_hash TEXT, created_at TEXT);");
ensurePositionCatalog($pdo);
checkPosition(in_array('Legacy custom position', simulationPositions($pdo), true), 'Migration retains custom assignments');
checkPosition(count(simulationPositions($pdo)) === count(SIMULATION_POSITIONS) + 1, 'Defaults seeded once');
$actor = ['id' => 9, 'full_name' => 'Admin', 'role' => 'admin'];
function positionId(string $name): int {
    global $pdo;
    $stmt = $pdo->prepare('SELECT id FROM simulation_positions WHERE name = ?');
    $stmt->execute([$name]);
    return (int)$stmt->fetchColumn();
}
manageSimulationPosition($pdo, $actor, 'add', 0, 'State Emergency Manager', 'state');
manageSimulationPosition($pdo, $actor, 'add', 0, 'Local Emergency Manager', 'local_city');
checkPosition(positionSectorChannel($pdo, 'State Emergency Manager') === 'state', 'Explicit state sector used');
$stateId = positionId('State Emergency Manager');
$localId = positionId('Local Emergency Manager');
$pdo->exec("INSERT INTO users (id, position) VALUES (2, 'State Emergency Manager');
    INSERT INTO reports VALUES ('State Emergency Manager', 'State', 'State Emergency Manager');");
manageSimulationPosition($pdo, $actor, 'save', $stateId, 'State Emergency Director', 'federal');
checkPosition($pdo->query('SELECT position FROM users WHERE id = 2')->fetchColumn() === 'State Emergency Director', 'Rename updates assigned users');
checkPosition(positionSectorChannel($pdo, 'State Emergency Director') === 'federal', 'Rename saves sector');
checkPosition(positionSectorChannel($pdo, 'State Emergency Manager') === 'state', 'Original sector mapping retained');
checkPosition($pdo->query('SELECT submitter_position FROM reports')->fetchColumn() === 'State Emergency Manager', 'Historical report position retained');
checkPosition($pdo->query('SELECT collaborated_roles FROM reports')->fetchColumn() === 'State Emergency Manager', 'Historical collaborators retained');
$_SESSION['user'] = ['id' => 2, 'role' => 'student', 'position' => 'State Emergency Manager'];
$user = (new Auth($pdo))->requireLogin();
checkPosition($user['position'] === 'State Emergency Director', 'Signed-in users refresh assignments');
rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'retire', $stateId, '', ''), 'Cannot retire assigned users without replacement');
checkPosition(in_array('State Emergency Director', simulationPositions($pdo), true), 'Failed retire rolls back');
manageSimulationPosition($pdo, $actor, 'retire', $stateId, '', '', $localId);
checkPosition(!in_array('State Emergency Director', simulationPositions($pdo), true), 'Retired position hidden');
checkPosition($pdo->query('SELECT position FROM users WHERE id = 2')->fetchColumn() === 'Local Emergency Manager', 'Retirement reassigns users');
ensurePositionCatalog($pdo);
checkPosition(!in_array('State Emergency Director', simulationPositions($pdo), true), 'Migration does not undo retirement');
manageSimulationPosition($pdo, $actor, 'restore', $stateId, '', '');
checkPosition(in_array('State Emergency Director', simulationPositions($pdo), true), 'Restore returns choice');
foreach (['', 'bad;name', "bad\nname", str_repeat('a', 256)] as $invalid) {
    rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'add', 0, $invalid, 'state'), 'Invalid name rejected');
}
rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'add', 0, 'Local Emergency Manager', 'state'), 'Duplicate rejected');
rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'save', $stateId, 'Local Emergency Manager', 'state'), 'Duplicate rename rejected');
checkPosition(positionId('State Emergency Director') === $stateId, 'Duplicate rename unchanged');
rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'add', 0, 'Invalid sector', 'all'), 'General channel rejected');
rejectsPosition(fn() => manageSimulationPosition($pdo, ['role' => 'student'], 'retire', $localId, '', ''), 'Non-admin rejected');
rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'retire', $localId, '', '', $localId), 'Self replacement rejected');
rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'save', 9999, 'Missing', 'state'), 'Missing position rejected');
restorePositionCatalog($pdo, [['name' => 'Local Emergency Manager', 'is_active' => 0], ['name' => 'Archived backup role', 'is_active' => 0], ['name' => 'Custom backup role', 'is_active' => 1]]);
checkPosition(in_array('Local Emergency Manager', simulationPositions($pdo), true), 'Restore cannot retire occupied role');
checkPosition(!in_array('Archived backup role', simulationPositions($pdo), true), 'Restore preserves retirement');
checkPosition(in_array('Custom backup role', simulationPositions($pdo), true), 'Restore merges custom positions');
checkPosition((int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 5, 'Position changes audited');
// Fail a write midway through rename: user assignment and catalog must both roll back.
$pdo->exec("CREATE TRIGGER fail_sector BEFORE INSERT ON role_sector_overrides BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
rejectsPosition(fn() => manageSimulationPosition($pdo, $actor, 'save', $localId, 'Failed Rename', 'state'), 'Write failure propagates');
checkPosition(positionId('Local Emergency Manager') === $localId && positionId('Failed Rename') === 0, 'Rename rollback retains catalog');
checkPosition($pdo->query('SELECT position FROM users WHERE id = 2')->fetchColumn() === 'Local Emergency Manager', 'Rename rollback retains users');
$pdo->exec('DROP TRIGGER fail_sector');
// Render the actual management page with real admin authentication. Navigation is
// excluded because it depends on unrelated messaging and notification tables.
$pdo->exec("INSERT INTO users (id, full_name, role) VALUES (9, 'Admin', 'admin')");
$_SESSION['user'] = $actor;
$_SERVER['REQUEST_METHOD'] = 'GET';
$source = file_get_contents(__DIR__ . '/../public/manage_positions.php');
$source = preg_replace('/^session_start\(\);|^require(?:_once)? .*;$/m', '', $source);
$source = str_replace(['$pdo = getDb();', 'renderTopNav($user, $pdo);'], ['', ''], $source);
ob_start();
eval('?>' . $source);
$html = ob_get_clean();
checkPosition(str_contains($html, 'Add Position') && str_contains($html, 'Retire Position') && str_contains($html, 'Restore Position'), 'Page renders management actions');
checkPosition(str_contains($html, 'Custom backup role') && str_contains($html, 'Archived backup role'), 'Page renders active and retired custom positions');
checkPosition(str_contains($html, 'name="csrf_token"'), 'Forms carry CSRF protection');
checkPosition(substr_count($html, '<form ') === substr_count($html, '</form>'), 'All management forms close');
ob_end_clean();
echo "Position management regression checks passed.\n";
