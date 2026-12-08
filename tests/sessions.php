<?php
// Step 1.3: sessions stay alive and several tabs can be used at once.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$student = TestEnv::user('Tab Tester', 'student', 'Mayor');
$friend = TestEnv::user('Friend Fran', 'student', 'EMS');
$tab1 = (new Browser())->login($student);
$tab2 = $tab1->newTab();

// Chat: two tabs each load the composer, then both post.
$tab1->get('public/chat.php?channel=all');
$nonce1 = $tab1->field('message_nonce');
$tab2->get('public/chat.php?channel=all');
$nonce2 = $tab2->field('message_nonce');
check($nonce1 !== '' && $nonce1 !== $nonce2, 'Each open chat tab gets its own token');
$tab1->post('public/post_message.php', ['channel' => 'all', 'message' => 'From tab one', 'message_nonce' => $nonce1]);
$tab2->post('public/post_message.php', ['channel' => 'all', 'message' => 'From tab two', 'message_nonce' => $nonce2]);
$tab2->follow();
check(!$tab2->contains('already submitted'), 'Second tab is not told its message was already submitted');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM chat_messages WHERE user_id = ?", [$student['id']]) === 2, 'Both tabs posted');

// A double click (same token twice) still posts once.
$tab1->get('public/chat.php?channel=all');
$nonce = $tab1->field('message_nonce');
$tab1->post('public/post_message.php', ['channel' => 'all', 'message' => 'Double', 'message_nonce' => $nonce]);
$tab1->post('public/post_message.php', ['channel' => 'all', 'message' => 'Double', 'message_nonce' => $nonce]);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM chat_messages WHERE message = 'Double'") === 1, 'Reused chat token posts once');

// Chat polling does not burn the composer tokens of other tabs.
$tab1->get('public/chat.php?channel=all');
$keep = $tab1->field('message_nonce');
for ($i = 0; $i < 50; $i++) {
    $tab2->get('public/chat.php?ajax=1&channel=all');
}
$tab1->post('public/post_message.php', ['channel' => 'all', 'message' => 'After polling', 'message_nonce' => $keep]);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM chat_messages WHERE message = 'After polling'") === 1, 'Polling in one tab does not invalidate another tab');

// Private messages from two tabs.
$tab1->get('public/messages.php');
$dm1 = $tab1->field('message_nonce');
$tab2->get('public/messages.php');
$dm2 = $tab2->field('message_nonce');
foreach ([[$tab1, $dm1, 'One'], [$tab2, $dm2, 'Two']] as [$tab, $dmNonce, $subject]) {
    $tab->post('public/messages.php', ['action' => 'send', 'recipient_type' => 'individual', 'recipient_user_id' => $friend['id'], 'subject' => $subject, 'body' => 'Hello', 'message_nonce' => $dmNonce]);
}
check((int)TestEnv::scalar('SELECT COUNT(*) FROM private_messages WHERE sender_id = ?', [$student['id']]) === 2, 'Both tabs sent their private message');

// Signing in again in one tab does not break a form already open in another.
$tab1->get('public/submit_report.php');
$openForm = ['title' => 'Kept', 'body' => 'Body', 'save_mode' => 'draft', 'submission_token' => $tab1->field('submission_token'), 'csrf_token' => $tab1->field('csrf_token')];
$tab2->login($student);
$tab1->post('public/submit_report.php', $openForm);
check($tab1->status === 200 && $tab1->contains('Draft saved'), 'Form opened before re-login in another tab still submits');

// Heartbeat keeps the session alive and slides the cookie expiry.
$beat = $tab1->json('GET', 'public/api/session.php');
check(($beat['ok'] ?? false) === true && ($beat['idle_timeout'] ?? 0) >= 8 * 3600, 'Heartbeat answers with an 8 hour idle timeout');
check(preg_match('/expires=([^;]+)/i', $tab1->headers['set-cookie'] ?? '', $m) === 1 && strtotime($m[1]) > time() + 7 * 3600, 'Session cookie expiry slides forward');

// 30 idle minutes (past PHP's 24 minute default) no longer signs anyone out.
foreach (glob(TestEnv::$tmp . '/sessions/sess_*') as $file) {
    $data = file_get_contents($file);
    if (str_contains($data, 'Tab Tester')) {
        file_put_contents($file, preg_replace('/_last_activity\|i:\d+;/', '_last_activity|i:' . (time() - 30 * 60) . ';', $data));
    }
}
$tab1->get('public/home.php');
check($tab1->status === 200, 'Session survives 30 idle minutes');

// Signing out in one tab is detected by the other via JSON, not a redirect.
$tab2->get('public/logout.php');
$tab1->request('GET', 'public/api/session.php', [], ['X-Requested-With: fetch']);
check($tab1->status === 401, 'Other tab learns it was signed out');

done('sessions');
