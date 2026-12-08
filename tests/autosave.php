<?php
// Step 1.2: drafts survive logout, login and session timeout.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$student = TestEnv::user('Drew Drafter', 'student', 'Mayor');
$injectId = TestEnv::inject('Gas leak');
$b = (new Browser())->login($student);
$key = 'report:new:incident:' . $injectId;

// The report form opts into autosave with a per-incident key.
$b->get('public/submit_report.php?inject_id=' . $injectId);
check($b->contains('data-autosave="' . $key . '"'), 'Submit form has autosave key');
$token = $b->field('submission_token');

// Autosave stores the text server-side.
$fields = ['title' => 'Gas leak plan', 'body' => 'Half-written report text', 'submission_token' => $token, 'collaborated_roles[]' => ['EMS']];
$saved = $b->json('POST', 'public/api/autosave.php', ['key' => $key, 'fields' => json_encode($fields)]);
check(!empty($saved['saved_at']), 'Autosave returns a saved timestamp');
$fetched = $b->json('GET', 'public/api/autosave.php?key=' . urlencode($key));
check(($fetched['draft']['fields']['body'] ?? '') === 'Half-written report text', 'Draft is readable back');

// Logging out and back in keeps the draft and the page restores it.
$b->get('public/logout.php');
$b->login($student);
$b->get('public/submit_report.php?inject_id=' . $injectId);
check($b->contains('data-autosave-draft=') && $b->contains('Half-written report text'), 'Draft is embedded after logout/login');

// Drafts are private to their author.
$other = (new Browser())->login(TestEnv::user('Olive Other', 'student', 'EMS'));
$peek = $other->json('GET', 'public/api/autosave.php?key=' . urlencode($key));
check($peek['draft'] === null, 'Another user cannot read the draft');

// Signed out: the API answers 401 JSON (no redirect) so the page keeps the text.
$anon = new Browser();
$anon->request('POST', 'public/api/autosave.php', ['key' => $key, 'fields' => '{}'], ['X-Requested-With: fetch']);
check($anon->status === 401 && str_contains($anon->body, 'signed_out'), 'Signed-out autosave returns 401 JSON');

// CSRF: missing header is refused; a stale token gets the current one back.
$b->request('POST', 'public/api/autosave.php', ['key' => $key, 'fields' => '{}', 'csrf_token' => $b->csrf()]);
check($b->status === 403, 'Autosave without X-Requested-With is refused');
$b->request('POST', 'public/api/autosave.php', ['key' => $key, 'fields' => '{}', 'csrf_token' => 'stale'], ['X-Requested-With: fetch']);
$reply = json_decode($b->body, true);
check($b->status === 403 && ($reply['csrf'] ?? '') === $b->csrf(), 'Stale token is refused and the current token returned');
check(TestEnv::scalar('SELECT payload FROM autosave_drafts WHERE draft_key = ?', [$key]) !== '{}', 'Refused writes do not change the draft');

// Bad keys and payloads are rejected.
$bad = $b->request('POST', 'public/api/autosave.php', ['key' => '../etc', 'fields' => '{}', 'csrf_token' => $b->csrf()], ['X-Requested-With: fetch']);
check($b->status === 400, 'Invalid draft key rejected');

// Submitting clears the server draft and tells the browser to drop its local copy.
$b->get('public/submit_report.php?inject_id=' . $injectId);
$b->post('public/submit_report.php?inject_id=' . $injectId, ['title' => 'Gas leak plan', 'body' => 'Final text', 'save_mode' => 'submit', 'submission_token' => $token]);
check($b->status === 302, 'Report submits');
check(TestEnv::scalar('SELECT COUNT(*) FROM autosave_drafts WHERE draft_key = ?', [$key]) == 0, 'Successful submit clears the draft');
$b->follow();
check(str_contains($b->body, '"clearDrafts":["' . str_replace(':', ':', $key) . '"]'), 'Next page tells the browser to clear its local copy');

// Reflection and edit forms autosave too.
$b->get('public/reflection.php');
check($b->contains('data-autosave="reflection:day:1"'), 'Reflection form autosaves');
$reportId = (int)TestEnv::scalar('SELECT id FROM reports WHERE user_id = ?', [$student['id']]);
$b->get('public/edit_report.php?id=' . $reportId);
check($b->contains('data-autosave="report:edit:' . $reportId . '"'), 'Edit form autosaves');

// Session timeout: signing in again returns the user to the page they were on.
$expired = (new Browser())->login($student);
$sessionFile = glob(TestEnv::$tmp . '/sessions/sess_*');
foreach ($sessionFile as $file) {
    $data = file_get_contents($file);
    if (str_contains($data, 'Drew Drafter')) {
        // Age the session past the idle timeout.
        file_put_contents($file, preg_replace('/_last_activity\|i:\d+;/', '_last_activity|i:' . (time() - 9 * 3600) . ';', $data));
    }
}
$expired->get('public/submit_report.php?inject_id=' . $injectId);
check($expired->status === 302 && str_contains((string)$expired->location, 'login.php?expired=1'), 'Idle session sends the user to sign in with an explanation');
$expired->follow();
check($expired->contains('Your session timed out'), 'Login page explains the timeout');
$expired->post('public/login.php', ['form_action' => 'login', 'email' => $student['email'], 'password' => TEST_PASSWORD]);
check(str_contains((string)$expired->location, 'public/submit_report.php?inject_id=' . $injectId), 'After sign-in the user returns to the report page');

done('autosave');
