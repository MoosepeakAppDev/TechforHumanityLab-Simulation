<?php
// Step 7.2: the role selector can show only filled roles.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$student = TestEnv::user('Sam Student', 'student', 'Mayor');
TestEnv::user('Eli Ems', 'student', 'EMS');
$dual = TestEnv::user('Dana Dual', 'student', 'Police Chief NYPD');
setUserAdditionalPositions(TestEnv::$pdo, $dual['id'], 'Police Chief NYPD', ['NY Governor']);
$b = (new Browser())->login($student);

$b->get('public/submit_report.php');
check($b->contains('data-filled-toggle checked') && $b->contains('Show only filled roles (3 of'), 'Report form offers a filled-roles filter (on by default)');
check(preg_match('/data-filled="1"><input[^>]+value="EMS"[^>]*><span>EMS<small class="holder-names">Eli Ems</', $b->body) === 1, 'Filled roles are marked and show who holds them');
check(preg_match('/data-filled="1"><input[^>]+value="NY Governor"/', $b->body) === 1, 'Additional roles count as filled');
check(preg_match('/data-filled="0"><input[^>]+value="FEMA Administrator"[^>]*><span>FEMA Administrator<small class="holder-names">Vacant</', $b->body) === 1, 'Vacant roles are marked');

// Tag a vacant role, then edit: it stays visible because it is ticked.
$b->post('public/submit_report.php', ['title' => 'Plan', 'body' => 'Body', 'save_mode' => 'draft', 'submission_token' => $b->field('submission_token'), 'collaborated_roles' => ['FEMA Administrator', 'EMS']]);
$id = (int)TestEnv::scalar("SELECT id FROM reports WHERE title = 'Plan'");
$b->get('public/edit_report.php?id=' . $id);
check(preg_match('/data-filled="0"><input[^>]+value="FEMA Administrator" checked/', $b->body) === 1, 'Edit form keeps a ticked vacant role checked');
check($b->contains('data-filled-toggle'), 'Edit form has the same filter');

$b->get('public/role_directory.php?filled=1');
check(!$b->contains('Vacant role') && $b->contains('Eli Ems'), 'Directory option to show only filled roles');

done('filled_roles');
