<?php
// Step 1.1: report submission is idempotent.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$author = TestEnv::user('Avery Author', 'student', 'Mayor');
$partner = TestEnv::user('Parker Partner', 'student', 'EMS');
$injectId = TestEnv::inject('Bridge fire');
$a = (new Browser())->login($author);

$reportCount = fn() => (int)TestEnv::scalar('SELECT COUNT(*) FROM reports');
$pointCount = fn($userId) => (int)TestEnv::scalar("SELECT COUNT(*) FROM point_events WHERE user_id = ? AND event_type = 'report_submitted'", [$userId]);

// 1. Double click: the same rendered form posted twice creates one report.
$a->get('public/submit_report.php?inject_id=' . $injectId);
$token = $a->field('submission_token');
check(strlen($token) === 32, 'Form carries a submission token');
$form = ['title' => 'Bridge fire response', 'body' => 'Closing lanes.', 'save_mode' => 'submit', 'submission_token' => $token, 'linked_inject_ids' => [$injectId], 'collaborated_roles' => ['EMS']];
$a->post('public/submit_report.php', $form);
check($a->status === 302, 'First submit redirects');
$firstId = (int)TestEnv::scalar('SELECT id FROM reports ORDER BY id DESC LIMIT 1');
$a->post('public/submit_report.php', $form);
check($a->status === 302 && str_contains((string)$a->location, 'report_id=' . $firstId), 'Second post returns the existing report');
check($reportCount() === 1, 'Double submit created exactly one report');
check($pointCount($author['id']) === 1, 'Double submit awarded one point');
$a->follow();
check($a->contains('already submitted, so no duplicate was created'), 'User is told no duplicate was created');

// 2. Retry with a fresh form but identical text within minutes is also deduplicated.
$a->get('public/submit_report.php');
$retry = $form;
$retry['submission_token'] = $a->field('submission_token');
unset($retry['linked_inject_ids']);
$a->post('public/submit_report.php', $retry);
check($reportCount() === 1 && str_contains((string)$a->location, 'report_id=' . $firstId), 'Identical resubmission from a new form is deduplicated');

// 3. Concurrent posts of the same token: the unique index lets one win.
$a->get('public/submit_report.php');
$race = ['title' => 'Race', 'body' => 'Race body', 'save_mode' => 'submit', 'submission_token' => $a->field('submission_token'), 'csrf_token' => $a->csrf()];
$handles = [];
$multi = curl_multi_init();
$jar = (new ReflectionProperty(Browser::class, 'jar'))->getValue($a);
for ($i = 0; $i < 4; $i++) {
    $ch = curl_init('http://127.0.0.1:' . TestEnv::$port . '/public/submit_report.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($race), CURLOPT_COOKIEFILE => $jar, CURLOPT_RETURNTRANSFER => true]);
    curl_multi_add_handle($multi, $ch);
    $handles[] = $ch;
}
do { curl_multi_exec($multi, $running); curl_multi_select($multi); } while ($running > 0);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM reports WHERE title = 'Race'") === 1, 'Concurrent posts of one form create one report');

// 4. Draft then submit from the same form updates the draft instead of inserting.
$a->get('public/submit_report.php');
$draftForm = ['title' => 'Draft first', 'body' => 'v1', 'save_mode' => 'draft', 'submission_token' => $a->field('submission_token')];
$a->post('public/submit_report.php', $draftForm);
$a->post('public/submit_report.php', $draftForm);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM reports WHERE title = 'Draft first'") === 1, 'Saving a draft twice keeps one draft');
$draftForm['save_mode'] = 'submit';
$draftForm['body'] = 'v2';
$a->post('public/submit_report.php', $draftForm);
check(TestEnv::scalar("SELECT status FROM reports WHERE title = 'Draft first'") === 'submitted', 'Submitting from the draft form submits that draft');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM reports WHERE title = 'Draft first'") === 1, 'Draft promotion does not duplicate');

// 5. A tagged collaborator filing the same incident is warned and must confirm.
$p = (new Browser())->login($partner);
$p->get('public/submit_report.php?inject_id=' . $injectId);
$partnerForm = ['title' => 'My bridge report', 'body' => 'EMS staged.', 'save_mode' => 'submit', 'submission_token' => $p->field('submission_token'), 'linked_inject_ids' => [$injectId]];
$p->post('public/submit_report.php', $partnerForm);
check($p->status === 200 && $p->contains('This incident already has a report'), 'Collaborator sees the existing report');
check($p->contains('EMS staged.'), 'Collaborator keeps the typed text');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM reports WHERE user_id = ?", [$partner['id']]) === 0, 'No duplicate created without confirmation');
$partnerForm['confirm_duplicate'] = '1';
$p->post('public/submit_report.php', $partnerForm);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM reports WHERE user_id = ?", [$partner['id']]) === 1, 'Confirmed separate report is created');

// 6. Edit form double-submit saves once.
$versions = fn() => (int)TestEnv::scalar('SELECT COUNT(*) FROM report_versions WHERE report_id = ?', [$firstId]);
$a->get('public/edit_report.php?id=' . $firstId);
$edit = ['id' => $firstId, 'title' => 'Bridge fire response', 'body' => 'Closing lanes. Updated.', 'save_mode' => 'submit', 'collaborated_roles' => ['EMS'], 'linked_inject_ids' => [$injectId]];
$a->post('public/edit_report.php', $edit);
$a->post('public/edit_report.php', $edit);
check($versions() === 1, 'Double-submitted edit stores one version');
check($a->contains('already submitted and has no new changes'), 'Second identical edit is a no-op');

// 7. Someone else's token cannot hijack their report.
$p->get('public/submit_report.php');
$p->post('public/submit_report.php', ['title' => 'Hijack', 'body' => 'x', 'save_mode' => 'draft', 'submission_token' => $token]);
check(TestEnv::scalar('SELECT title FROM reports WHERE id = ?', [$firstId]) === 'Bridge fire response', 'Foreign token does not touch another user\'s report');

done('report_submission');
