<?php
// Usage: php tools/migrate.php status | up | down [steps]
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';

$command = $argv[1] ?? 'status';
$pdo = getDb(); // Connecting applies pending migrations, so `up` is implicit.

if ($command === 'status') {
    $applied = array_flip(appliedMigrations($pdo));
    foreach (array_keys(appMigrations()) as $name) {
        echo (isset($applied[$name]) ? '[x] ' : '[ ] ') . $name . PHP_EOL;
    }
} elseif ($command === 'up') {
    $ran = runMigrations($pdo);
    echo $ran ? 'Applied: ' . implode(', ', $ran) . PHP_EOL : 'Nothing to apply.' . PHP_EOL;
} elseif ($command === 'down') {
    $steps = max(1, (int)($argv[2] ?? 1));
    $reverted = rollbackMigrations($pdo, $steps);
    // Prevent the next web request from immediately re-applying the rollback.
    setSimulationSetting($pdo, 'schema_version', 'rolled-back');
    setSimulationSetting($pdo, 'migrations_paused', '1');
    echo $reverted ? 'Reverted: ' . implode(', ', $reverted) . PHP_EOL : 'Nothing to roll back.' . PHP_EOL;
    echo 'Automatic migration is paused. Run `php tools/migrate.php up` to resume.' . PHP_EOL;
} else {
    fwrite(STDERR, "Usage: php tools/migrate.php status | up | down [steps]\n");
    exit(1);
}
if ($command === 'up') {
    setSimulationSetting($pdo, 'migrations_paused', '0');
}
