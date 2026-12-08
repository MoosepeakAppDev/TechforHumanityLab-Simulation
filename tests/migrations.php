<?php
// Every migration can be rolled back and re-applied on MySQL, and rolling back
// never touches rows in pre-existing tables.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();
$pdo = TestEnv::$pdo;

$author = TestEnv::user('Mig Author', 'student', 'Mayor');
$partner = TestEnv::user('Mig Partner', 'student', 'EMS');
$pdo->prepare("INSERT INTO reports (title, body, status, user_id, submitted_by_name, collaborated_roles, report_type) VALUES ('Kept', 'Body', 'submitted', ?, 'Mig Author', 'EMS', 'incident')")->execute([$author['id']]);
$pdo->prepare("INSERT INTO point_events (user_id, event_type, points) VALUES (?, 'login', 1)")->execute([$author['id']]);
$snapshot = fn() => [
    TestEnv::rows('SELECT id, title, body, status, user_id, collaborated_roles FROM reports ORDER BY id'),
    TestEnv::rows('SELECT id, user_id, event_type, points FROM point_events ORDER BY id'),
    TestEnv::rows('SELECT id, full_name, position, role FROM users ORDER BY id'),
];
$before = $snapshot();
$all = array_keys(appMigrations());
check(appliedMigrations($pdo) === $all, 'All migrations applied on a fresh database');

$reverted = rollbackMigrations($pdo, count($all));
check(count($reverted) === count($all) && appliedMigrations($pdo) === [], 'Every migration rolls back');
check(!migrationColumnExists($pdo, 'reports', 'submission_token') && !migrationTableExists($pdo, 'autosave_drafts'), 'Rolled-back columns and tables are gone');
check(!migrationColumnExists($pdo, 'point_events', 'award_key') && !migrationColumnExists($pdo, 'notifications', 'type'), 'Point and notification columns removed');
check(!migrationTableExists($pdo, 'report_collaborators') && !migrationTableExists($pdo, 'user_positions'), 'Derived tables removed');
check($snapshot() === $before, 'Rollback leaves existing participant data untouched');

runMigrations($pdo);
check(appliedMigrations($pdo) === $all, 'Migrations re-apply cleanly');
check($snapshot() === $before, 'Re-applying leaves existing data untouched');
check((int)TestEnv::scalar('SELECT COUNT(*) FROM report_collaborators WHERE user_id = ?', [$partner['id']]) === 1, 'Collaborator backfill resolves existing tags');
check(TestEnv::scalar('SELECT notified_at FROM report_collaborators WHERE user_id = ?', [$partner['id']]) !== null, 'Backfilled tags do not trigger notifications');
check(runMigrations($pdo) === [], 'Running again is a no-op');

done('migrations');
