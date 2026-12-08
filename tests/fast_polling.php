<?php
// Fast polling: public/api/changes.php tells each browser which of its scopes
// changed, without a database connection, a session write or a session lock.
// Notification delivery still goes through notifications.php (see
// tests/notifications.php); this suite checks the signals that trigger it.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$pdo = TestEnv::$pdo;
$mayor = TestEnv::user('Morgan Mayor', 'student', 'Mayor');
$ems = TestEnv::user('Eli Ems', 'student', 'EMS');
$fed = TestEnv::user('Fay Federal', 'student', 'FEMA Administrator');
$bridge = TestEnv::inject('Bridge fire', ['required_positions' => 'Mayor; EMS']);

$changes = static function (Browser $b): array {
    $b->request('GET', 'public/api/changes.php');
    $data = json_decode($b->body, true);
    return is_array($data) ? $data : [];
};
$changed = static fn(array $before, array $after): array => array_keys(array_filter($after['v'] ?? [], static fn($v, $k) => ($before['v'][$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));

// Signed out: 401, no data.
$anon = new Browser();
$anon->request('GET', 'public/api/changes.php');
check($anon->status === 401 && !str_contains($anon->body, '"v"'), 'Signed-out check answers 401');

$m = (new Browser())->login($mayor);
$e = (new Browser())->login($ems);
$f = (new Browser())->login($fed);

// A page load stores the user's scopes and embeds the current versions.
$e->get('public/home.php');
preg_match('/window\.SIM_APP_CONFIG = (\{.*?\});<\/script>/s', $e->body, $cfg);
$config = json_decode($cfg[1] ?? '{}', true);
$emsScope = 'u' . $ems['id'];
check(isset($config['changes']['versions'][$emsScope], $config['changes']['versions']['g'], $config['changes']['versions']['c-all'], $config['changes']['versions']['c-local_city']), 'Page config carries the starting versions of the user\'s scopes');
check(!isset($config['changes']['versions']['c-federal']) && !isset($config['changes']['versions']['c-red_team_ops']), 'Only channels the user can read are watched');
$e0 = $changes($e);
check($e->status === 200 && $e0['v'] === $config['changes']['versions'], 'The check matches the page\'s starting versions when nothing happened');
check(strlen($e->body) < 300 && ($e->headers['cache-control'] ?? '') === 'no-store', 'An idle check is a tiny, uncached response');

// Stale session (no scopes stored yet) asks for a full fetch.
$fresh = (new Browser())->login(TestEnv::user('Nia New', 'student', 'NY Governor'));
$staleReply = $changes($fresh);
check(($staleReply['stale'] ?? false) === true, 'Before any page load the check asks for a full fetch');

// Direct message: only the recipient's inbox scope changes.
$m->get('public/home.php');
$m0 = $changes($m);
$f->get('public/home.php');
$f0 = $changes($f);
$m->get('public/messages.php');
$m->post('public/messages.php', ['action' => 'send', 'recipient_type' => 'individual', 'recipient_user_id' => $ems['id'], 'subject' => 'Shelter', 'body' => 'Can EMS staff the shelter?', 'message_nonce' => $m->field('message_nonce')]);
$e1 = $changes($e);
check($changed($e0, $e1) === [$emsScope], 'A direct message changes only the recipient\'s inbox scope');
check($changed($f0, $changes($f)) === [], 'Unrelated users see no change');
// The recipient's full fetch then shows the unread DM.
$feed = $e->json('GET', 'public/api/notifications.php?since=0');
check($feed['unread_dm'] === 1, 'The follow-up full fetch shows the unread message');

// Reading the message in one tab signals the user's other tabs to drop the badge.
$e->get('public/messages.php?thread_id=' . (int)TestEnv::scalar('SELECT MAX(id) FROM private_messages'));
$e2 = $changes($e->newTab());
check($changed($e1, $e2) === [$emsScope], 'Reading a message signals the user\'s other tabs');
$e->get('public/home.php');
$e2 = $changes($e);

// Chat post in a sector channel: members of that channel see it, others do not.
$m->get('public/chat.php?channel=local_city');
check($m->contains('data-chat-scope="c-local_city"'), 'The chat feed knows its scope');
$m->post('public/post_message.php', ['channel' => 'local_city', 'message' => 'Road closures on FDR', 'message_nonce' => $m->field('message_nonce')]);
$e3 = $changes($e);
check($changed($e2, $e3) === ['c-local_city'], 'A sector chat post changes that channel\'s scope for members');
$f1 = $changes($f);
check(!isset($f1['v']['c-local_city']) && $changed($f0, $f1) === [], 'Non-members are not told about the sector channel');

// Mention: the channel and the mentioned user's inbox both change.
$f->get('public/chat.php?channel=all');
$f->post('public/post_message.php', ['channel' => 'all', 'message' => '@Eli please confirm', 'message_nonce' => $f->field('message_nonce')]);
$e4 = $changes($e);
$diff = $changed($e3, $e4);
sort($diff);
check($diff === ['c-all', $emsScope], 'A mention changes the channel and the mentioned user\'s inbox');

// Incident thread: watched once the incident page has been opened.
$e->get('public/incident.php?id=' . $bridge);
check($e->contains('data-chat-scope="i' . $bridge . '"'), 'The incident thread knows its scope');
$e5 = $changes($e);
check(isset($e5['v']['i' . $bridge]), 'Opening an incident watches its thread');
$m->get('public/incident.php?id=' . $bridge);
$m->post('public/post_message.php', ['channel' => 'incident', 'inject_id' => $bridge, 'message' => 'Staging on the Manhattan side', 'message_nonce' => $m->field('message_nonce')]);
$e6 = $changes($e);
$diff = $changed($e5, $e6);
sort($diff);
check($diff === ['i' . $bridge, $emsScope], 'A thread post changes the thread scope (and notifies the required role)');

// Report status change reaches the author through their inbox scope.
$m->get('public/home.php');
$m1 = $changes($m);
$pdo->prepare("INSERT INTO reports (title, body, status, user_id, submitted_by_name) VALUES ('Mayor report', 'Body', 'submitted', ?, 'Morgan Mayor')")->execute([$mayor['id']]);
$reportId = (int)$pdo->lastInsertId();
notifyReportStatusChange($pdo, $reportId, 'needs_revision', 'Mayor report', 'More detail');
check(in_array('u' . $mayor['id'], $changed($m1, $changes($m)), true), 'A report status change signals the author');

// Simulation reset changes the global scope for everyone.
$e7 = $changes($e);
bumpChangeScopes(['g']);
check($changed($e7, $changes($e)) === ['g'], 'A global change reaches every user');

// The check neither writes the session nor extends the cookie.
$sessionFiles = glob(TestEnv::$tmp . '/sessions/sess_*');
clearstatcache();
$before = array_map('filemtime', $sessionFiles);
$beforeContent = array_map('file_get_contents', $sessionFiles);
sleep(1);
for ($i = 0; $i < 5; $i++) {
    $changes($e);
}
clearstatcache();
check(array_map('file_get_contents', $sessionFiles) === $beforeContent && array_map('filemtime', $sessionFiles) === $before, 'The check never writes the session');
check(!isset($e->headers['set-cookie']), 'The check does not slide the session cookie');

// The check does not open a database connection.
$connections = static fn() => (int)$pdo->query("SHOW GLOBAL STATUS LIKE 'Connections'")->fetch()['Value'];
$c0 = $connections();
for ($i = 0; $i < 20; $i++) {
    $changes($e);
}
check($connections() - $c0 === 0, 'Twenty checks open no database connections');

// An expired session is signed out for the check too.
$idle = new Browser();
$idle->login(TestEnv::user('Ida Idle', 'student', 'NY Senator'));
$idle->get('public/home.php');
foreach (glob(TestEnv::$tmp . '/sessions/sess_*') as $file) {
    $raw = file_get_contents($file);
    if (str_contains($raw, 'Ida Idle')) {
        file_put_contents($file, preg_replace('/_last_activity\|i:\d+;/', '_last_activity|i:' . (time() - 9 * 3600) . ';', $raw));
    }
}
$idle->request('GET', 'public/api/changes.php');
check($idle->status === 401, 'An idle-expired session gets 401 from the check');

// Signals unavailable: pages get no change config and fall back to slow polling.
$client = file_get_contents(TestEnv::$root . '/assets/app.js');
check(str_contains($client, "setInterval(pollNotifications, 15000)") && str_contains($client, 'setInterval(poll, 8000)'), 'Client keeps slow polling as the fallback');

// Cost: changes.php vs the full notifications fetch on the test server.
$time = static function (callable $fn, int $n): float {
    $start = hrtime(true);
    for ($i = 0; $i < $n; $i++) {
        $fn();
    }
    return (hrtime(true) - $start) / $n / 1e6;
};
$cheap = $time(static fn() => $e->request('GET', 'public/api/changes.php'), 100);
$full = $time(static fn() => $e->json('GET', 'public/api/notifications.php?since=0&chat_since=0'), 100);
fwrite(STDERR, sprintf("  changes.php %.2f ms/request, notifications.php %.2f ms/request (built-in server, round trip)\n", $cheap, $full));
check($cheap < $full, 'The change check is cheaper than a full fetch');

done('fast_polling');
