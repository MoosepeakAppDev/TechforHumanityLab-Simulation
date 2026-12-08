<?php
// Starts a throwaway, seeded copy of the site for manual testing:
//   php tests/dev_server.php            (Ctrl+C to stop; the database is dropped)
// Every account's password is "password1234". Not run by tests/run.php.
if (($argv[1] ?? '') === '--run-by-suite') {
    exit(0);
}
require __DIR__ . '/lib/harness.php';
TestEnv::boot();
$pdo = TestEnv::$pdo;

$accounts = [
    TestEnv::user('Ada Admin', 'admin', ''),
    TestEnv::user('Sam Student', 'student', 'Mayor'),
    TestEnv::user('Eli Ems', 'student', 'EMS'),
    TestEnv::user('Gia Governor', 'student', 'NY Governor'),
    TestEnv::user('Fay Federal', 'student', 'FEMA Administrator'),
    TestEnv::user('Rae Red', 'red_team', 'Red Team 1'),
    TestEnv::user('Dana Dual', 'student', 'Police Chief NYPD'),
];
setUserAdditionalPositions($pdo, $accounts[6]['id'], 'Police Chief NYPD', ['Chief, Fire Department of New York']);
TestEnv::inject('Bridge fire', ['description' => 'Smoke reported on the Brooklyn Bridge.', 'location' => 'Brooklyn Bridge, New York, NY', 'latitude' => 40.7061, 'longitude' => -73.9969]);
TestEnv::inject('Substation outage', ['description' => 'Con Edison substation offline.', 'location' => 'East 14th Street, New York, NY', 'latitude' => 40.7318, 'longitude' => null]);
TestEnv::inject('Hospital surge', ['description' => 'ER at capacity.', 'location' => 'Bellevue Hospital, New York, NY', 'latitude' => 40.7392, 'longitude' => -73.9754]);
$pdo->prepare("INSERT INTO news_items (headline, body, release_day) VALUES ('Storm makes landfall', 'Sandy reaches the coast.', 1)")->execute();

echo 'Test site: http://127.0.0.1:' . TestEnv::$port . "/public/login.php\n";
foreach ($accounts as $account) {
    echo str_pad($account['role'], 9) . ' ' . $account['email'] . "\n";
}
echo "Password for all accounts: " . TEST_PASSWORD . "\nPress Ctrl+C to stop.\n";
if (getenv('DEV_SERVER_PORT_FILE')) {
    file_put_contents(getenv('DEV_SERVER_PORT_FILE'), (string)TestEnv::$port);
}
pcntl_async_signals(true);
pcntl_signal(SIGINT, static function () { TestEnv::shutdown(); exit(0); });
pcntl_signal(SIGTERM, static function () { TestEnv::shutdown(); exit(0); });
while (true) {
    sleep(1);
}
