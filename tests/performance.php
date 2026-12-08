<?php
// Step 1.7: live feeds poll cheaply and long lists are paginated.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$student = TestEnv::user('Perf Student', 'student', 'Mayor');
$pdo = TestEnv::$pdo;
$insert = $pdo->prepare("INSERT INTO chat_messages (sender_name, message, user_id, channel) VALUES ('Perf Student', ?, ?, 'all')");
for ($i = 1; $i <= 120; $i++) {
    $insert->execute(['Message ' . $i, $student['id']]);
}
for ($i = 1; $i <= 30; $i++) {
    TestEnv::inject('Incident ' . $i, ['image_path' => 'assets/uploads/map-injects/x' . $i . '.png']);
}
$b = (new Browser())->login($student);

// Chat page renders the latest 30 and polls a JSON feed instead of reloading the page.
$b->get('public/chat.php?channel=all');
check(substr_count($b->body, 'data-message-id=') === 30, 'Chat renders the latest 30 messages');
check($b->contains('Message 120') && !$b->contains('>Message 90<'), 'Newest messages are shown');
check(!$b->contains('setInterval(refreshChat, 5000)') && $b->contains('data-live-chat data-chat-channel="all"'), 'Chat polls the incremental JSON feed');
check($b->contains('role="log"'), 'Chat feed is announced to screen readers as a log');
$lastId = (int)TestEnv::scalar('SELECT MAX(id) FROM chat_messages');

$idle = $b->json('GET', 'public/api/chat.php?channel=all&after_id=' . $lastId);
check($idle['messages'] === [] && strlen($b->body) < 200, 'An idle poll returns an empty, tiny response');
$insert->execute(['Brand new <b>message</b>', $student['id']]);
$fresh = $b->json('GET', 'public/api/chat.php?channel=all&after_id=' . $lastId);
check(count($fresh['messages']) === 1 && $fresh['messages'][0]['message'] === 'Brand new <b>message</b>', 'Poll returns only the new message (as text)');
$older = $b->json('GET', 'public/api/chat.php?channel=all&before_id=' . ($lastId - 29));
check(count($older['messages']) === 30 && $older['has_more'] === true, 'Older messages load a page at a time');
$b->request('GET', 'public/api/chat.php?channel=red_team_ops', [], ['X-Requested-With: fetch']);
check($b->status === 403, 'Chat feed enforces channel access');

// Map: every incident is a pin, but cards are paginated and images lazy-load.
$b->get('public/map_live.php');
preg_match('/const points = (\[.*?\]);/s', $b->body, $m);
check(count(json_decode($m[1], true)) === 30, 'All incidents are sent to the map');
check(substr_count($b->body, 'class="button-link" href="/public/submit_report.php?inject_id=') === 12, 'Incident cards are paginated (12 per page)');
check($b->contains('Page 1 of 3') && $b->contains('loading="lazy"'), 'Pager shown and card images lazy-load');
check($b->contains('preferCanvas: true'), 'Map vectors use the canvas renderer');
$b->get('public/map_live.php?page=3');
check(substr_count($b->body, 'class="button-link" href="/public/submit_report.php?inject_id=') === 6, 'Last incident page has the remainder');

// Long lists paginate.
$n = $pdo->prepare('INSERT INTO notifications (user_id, title) VALUES (?, ?)');
for ($i = 0; $i < 60; $i++) {
    $n->execute([$student['id'], 'Note ' . $i]);
}
$b->get('public/notifications.php');
check(substr_count($b->body, 'class="notification-item') === 25 && $b->contains('Page 1 of 3'), 'Notifications paginate');
$b->get('public/activity.php');
check(substr_count($b->body, 'class="feed-item activity-item') <= 30, 'Activity feed paginates');

// Instructor alert scan runs at most once a minute.
$admin = (new Browser())->login(TestEnv::user('Perf Admin', 'admin', ''));
$admin->get('public/home.php');
$firstScan = (int)getSimulationSetting($pdo, 'instructor_alerts_scanned_at', '0');
setSimulationSetting($pdo, 'instructor_alerts_scanned_at', (string)($firstScan + 5));
$admin->get('public/home.php');
check((int)getSimulationSetting($pdo, 'instructor_alerts_scanned_at', '0') === $firstScan + 5, 'Alert scan is throttled');

done('performance');
