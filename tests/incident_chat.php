<?php
// Step 5.1: incident-specific chat threads.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$mayor = TestEnv::user('Morgan Mayor', 'student', 'Mayor');
$ems = TestEnv::user('Eli Ems', 'student', 'EMS');
$gov = TestEnv::user('Gia Governor', 'student', 'NY Governor');
$bridge = TestEnv::inject('Bridge fire', ['required_positions' => 'Mayor; EMS']);
$other = TestEnv::inject('Other incident');
$future = TestEnv::inject('Tomorrow', ['release_day' => 3]);
$m = (new Browser())->login($mayor);
$e = (new Browser())->login($ems);
$g = (new Browser())->login($gov);

$m->get('public/incident.php?id=' . $bridge);
check($m->contains('Incident thread') && $m->contains('data-chat-inject-id="' . $bridge . '"'), 'Incident page has a live thread');
$m->post('public/post_message.php', ['channel' => 'incident', 'inject_id' => $bridge, 'message' => 'Staging at the Manhattan side @Gia', 'message_nonce' => $m->field('message_nonce')]);
check(str_contains((string)$m->location, 'incident.php?id=' . $bridge . '#incident-chat'), 'Posting returns to the incident thread');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM chat_messages WHERE channel = 'incident' AND inject_id = ?", [$bridge]) === 1, 'Message stored against the incident');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'chat' AND title LIKE 'New message on incident%'", [$ems['id']]) === 1, 'Required-role holders are notified');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'mention'", [$gov['id']]) === 1, '@mentions in the thread notify');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'chat'", [$gov['id']]) === 0, 'Mentioned users are not double-notified');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ?", [$mayor['id']]) === 0, 'The poster is not notified');

// Replies notify earlier posters too.
$g->get('public/incident.php?id=' . $bridge);
$g->post('public/post_message.php', ['channel' => 'incident', 'inject_id' => $bridge, 'message' => 'State resources en route', 'message_nonce' => $g->field('message_nonce')]);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'chat'", [$mayor['id']]) === 1, 'Earlier posters are notified of replies');

// The thread feed is incremental and scoped to the incident.
$first = (int)TestEnv::scalar("SELECT MIN(id) FROM chat_messages WHERE inject_id = ?", [$bridge]);
$feed = $e->json('GET', 'public/api/chat.php?channel=incident&inject_id=' . $bridge . '&after_id=' . $first);
check(count($feed['messages']) === 1 && $feed['messages'][0]['message'] === 'State resources en route', 'Thread feed returns new messages only');
$otherFeed = $e->json('GET', 'public/api/chat.php?channel=incident&inject_id=' . $other);
check($otherFeed['messages'] === [], 'Threads are separate per incident');
$e->request('GET', 'public/api/chat.php?channel=incident&inject_id=' . $future, [], ['X-Requested-With: fetch']);
check($e->status === 403, 'Unreleased incident threads are not readable');
$e->get('public/incident.php?id=' . $bridge);
$e->post('public/post_message.php', ['channel' => 'incident', 'inject_id' => $future, 'message' => 'Early', 'message_nonce' => $e->field('message_nonce')]);
check($e->status === 403 && (int)TestEnv::scalar('SELECT COUNT(*) FROM chat_messages WHERE inject_id = ?', [$future]) === 0, 'Cannot post to unreleased incidents');

// Incident messages do not leak into sector channels.
$e->get('public/chat.php?channel=all');
check(!$e->contains('Staging at the Manhattan side'), 'Incident messages stay out of the main chat');
$e->get('public/incident.php?id=' . $bridge);
check($e->contains('Staging at the Manhattan side') && $e->contains('State resources en route'), 'Thread history shows on the incident page');

done('incident_chat');
