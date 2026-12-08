<?php
// Step 2: notification delivery for DMs, chat, @mentions, collaborator tags,
// report status changes and reminders; badges, mark-as-read and mutes.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$mayor = TestEnv::user('Morgan Mayor', 'student', 'Mayor');
$ems = TestEnv::user('Eli Ems', 'student', 'EMS');
$fed = TestEnv::user('Fay Federal', 'student', 'FEMA Administrator');
$red = TestEnv::user('Rae Red', 'red_team', 'Red Team 1');
$admin = TestEnv::user('Ada Admin', 'admin', '');
$m = (new Browser())->login($mayor);
$e = (new Browser())->login($ems);
$f = (new Browser())->login($fed);
$r = (new Browser())->login($red);
$a = (new Browser())->login($admin);

$feed = fn(Browser $b, array $q = []) => $b->json('GET', 'public/api/notifications.php?' . http_build_query($q));
$typeCount = fn($user, $type) => (int)TestEnv::scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = ?', [$user['id'], $type]);

// Baseline ids so the feed returns only what follows.
$start = $feed($e);
$since = $start['latest_id'];
$chatSince = $start['latest_chat_id'];

// --- Direct messages: always a visible badge, even when muted.
$m->get('public/messages.php');
$m->post('public/messages.php', ['action' => 'send', 'recipient_type' => 'individual', 'recipient_user_id' => $ems['id'], 'subject' => 'Shelter', 'body' => 'Can EMS staff the shelter?', 'message_nonce' => $m->field('message_nonce')]);
check($typeCount($ems, 'dm') === 1, 'DM creates a dm notification');
$e->json('POST', 'public/api/notifications.php', ['action' => 'mute', 'types' => ['dm', 'mention']]);
$e->get('public/news.php');
check(preg_match('/data-dm-badge\s*aria-hidden="true">1</', $e->body) === 1, 'Header shows the unread DM badge on every page, even with DMs muted');
check($e->contains('aria-label="Messages, 1 unread"'), 'DM badge has a screen-reader label');
$data = $feed($e, ['since' => $since]);
check($data['unread_dm'] === 1, 'Feed reports the unread DM');
check($data['items'][0]['type'] === 'dm', 'Feed returns the new DM notification for a toast decision');
$e->json('POST', 'public/api/notifications.php', ['action' => 'mute', 'types' => []]);

// --- Chat posts in my channels (and not in others).
$m->get('public/chat.php?channel=local_city');
$m->post('public/post_message.php', ['channel' => 'local_city', 'message' => 'Road closures on FDR', 'message_nonce' => $m->field('message_nonce')]);
$data = $feed($e, ['since' => $since, 'chat_since' => $chatSince]);
check(($data['chat_unread']['local_city'] ?? 0) === 1 && $data['chat_unread_total'] >= 1, 'Channel member gets an unread chat count');
check(count($data['chat_items']) === 1 && $data['chat_items'][0]['sender'] === 'Morgan Mayor', 'Channel member gets the new post for a toast');
$fedData = $feed($f, ['chat_since' => $chatSince]);
check(!isset($fedData['chat_unread']['local_city']) && $fedData['chat_items'] === [], 'Users outside the channel are not notified');
check(($feed($m)['chat_unread']['local_city'] ?? 0) === 0, 'Your own posts are not unread');
$e->get('public/chat.php?channel=local_city');
check(($feed($e)['chat_unread']['local_city'] ?? -1) === 0, 'Opening the channel marks it read');

// --- @mentions by name, position and unique first name.
$f->get('public/chat.php?channel=all');
$f->post('public/post_message.php', ['channel' => 'all', 'message' => '@Mayor and @Eli please confirm. Not @Nobody.', 'message_nonce' => $f->field('message_nonce')]);
check($typeCount($mayor, 'mention') === 1 && $typeCount($ems, 'mention') === 1, '@Position and @FirstName mentions notify the right people');
check($typeCount($red, 'mention') === 0 && $typeCount($fed, 'mention') === 0, 'Unmentioned users and the sender are not notified');
$f->get('public/chat.php?channel=all');
$f->post('public/post_message.php', ['channel' => 'all', 'message' => 'thanks @morgan mayor!', 'message_nonce' => $f->field('message_nonce')]);
check($typeCount($mayor, 'mention') === 2, 'Full-name mention is case-insensitive');

// --- Collaborator tags: notified once; can open the report.
$m->get('public/submit_report.php');
$m->post('public/submit_report.php', ['title' => 'Shelter plan', 'body' => 'Opening shelters', 'save_mode' => 'submit', 'submission_token' => $m->field('submission_token'), 'collaborated_roles' => ['EMS']]);
$reportId = (int)TestEnv::scalar('SELECT id FROM reports WHERE title = ?', ['Shelter plan']);
check($typeCount($ems, 'collaborator') === 1, 'Tagged collaborator is notified');
check((int)TestEnv::scalar('SELECT COUNT(*) FROM report_collaborators WHERE report_id = ? AND user_id = ?', [$reportId, $ems['id']]) === 1, 'Tag is resolved to the user account');
$e->get('public/report_view.php?id=' . $reportId);
check($e->status === 200 && $e->contains('Shelter plan'), 'Collaborator can open the tagged report');
$m->get('public/edit_report.php?id=' . $reportId);
$m->post('public/edit_report.php', ['id' => $reportId, 'title' => 'Shelter plan', 'body' => 'Opening shelters v2', 'save_mode' => 'submit', 'collaborated_roles' => ['EMS']]);
check($typeCount($ems, 'collaborator') === 1, 'Re-saving does not re-notify');

// --- Report status: returned by red team, then accepted. Author and collaborator hear.
$r->get('public/red_team_queue.php');
$r->post('public/red_team_queue.php', ['action' => 'quick_review', 'report_id' => $reportId, 'status' => 'needs_revision', 'preset' => 'solid', 'feedback' => 'Add shelter capacity.']);
check($typeCount($mayor, 'report_status') === 1 && $typeCount($ems, 'report_status') === 1, 'Return for revision notifies author and collaborator');
check(str_contains((string)TestEnv::scalar("SELECT body FROM notifications WHERE user_id = ? AND type = 'report_status'", [$mayor['id']]), 'Add shelter capacity.'), 'Reviewer feedback is included');
$a->get('public/review_reports.php');
$a->post('public/review_reports.php', ['id' => $reportId, 'status' => 'accepted']);
check($typeCount($mayor, 'report_status') === 2, 'Acceptance notifies the author');
$a->post('public/review_reports.php', ['id' => $reportId, 'status' => 'accepted']);
check($typeCount($mayor, 'report_status') === 2, 'Saving the same status again does not re-notify');

// --- Mute, unread counts and mark-as-read.
$before = $feed($m)['unread'];
$m->json('POST', 'public/api/notifications.php', ['action' => 'mute', 'types' => ['report_status']]);
check($feed($m)['unread'] === $before - 2, 'Muted types drop out of the bell count');
$m->get('public/notifications.php');
check($m->contains('Report accepted'), 'Muted notifications are still listed');
$firstId = (int)TestEnv::scalar('SELECT MIN(id) FROM notifications WHERE user_id = ? AND is_read = 0', [$mayor['id']]);
$m->get('public/notifications.php?open=' . $firstId);
check($m->status === 302 && TestEnv::scalar('SELECT is_read FROM notifications WHERE id = ?', [$firstId]) == 1, 'Opening a notification marks it read');
$list = $feed($m, ['list' => 1])['list'];
check(count($list) >= 1 && isset($list[0]['type_label']), 'Dropdown list includes type labels');
$m->json('POST', 'public/api/notifications.php', ['action' => 'mark_all']);
check((int)TestEnv::scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$mayor['id']]) === 0, 'Mark all read');
$m->get('public/notifications.php');
$m->post('public/notifications.php', ['action' => 'mute', 'muted_types' => ['chat']]);
check(userMutedTypes(TestEnv::$pdo, $mayor['id']) === ['chat'], 'Mute settings form saves');
check($feed($m)['chat_unread'] === [], 'Muted chat has no unread chat badge');

// --- Reminders when the day starts (once per day).
$a->get('public/simulation_control.php');
$a->post('public/simulation_control.php', ['action' => 'advance_day']);
check($typeCount($ems, 'reminder') === 1, 'Students are reminded when the day\'s reflection opens');
$a->post('public/simulation_control.php', ['action' => 'pause']);
$a->post('public/simulation_control.php', ['action' => 'resume']);
check($typeCount($ems, 'reminder') === 1, 'Reminder is sent once per day');

// --- Badge markup is accessible.
$e->get('public/home.php');
check($e->contains('data-notification-toggle aria-expanded="false" aria-controls="notification-panel"'), 'Bell button exposes its dropdown state');
check($e->contains('role="region" aria-label="Recent notifications"'), 'Dropdown is a labelled region');

done('notifications');
