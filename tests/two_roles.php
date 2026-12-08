<?php
// Step 1.5: a person holding two roles sees their own view and can act in both.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

// Reproduction 1: the usual workaround was two accounts with the same name.
// Ownership was matched by display name, so each account saw and could edit the
// other's reports and received its notifications.
$mayorAccount = TestEnv::user('Jordan Lee', 'student', 'Mayor');
$emsAccount = TestEnv::user('Jordan Lee', 'student', 'EMS');
$mayor = (new Browser())->login($mayorAccount);
$mayor->get('public/submit_report.php');
$mayor->post('public/submit_report.php', ['title' => 'Mayor only report', 'body' => 'City hall', 'save_mode' => 'submit', 'submission_token' => $mayor->field('submission_token')]);
$reportId = (int)TestEnv::scalar('SELECT id FROM reports WHERE user_id = ?', [$mayorAccount['id']]);
$ems = (new Browser())->login($emsAccount);
$ems->get('public/my_reports.php');
check(!$ems->contains('Mayor only report'), 'Same-name account does not see the other account\'s reports');
$ems->get('public/edit_report.php?id=' . $reportId);
check($ems->status === 404, 'Same-name account cannot edit the other account\'s report');
check(reportOwnerIds(TestEnv::$pdo, $reportId) === [$mayorAccount['id']], 'Review notifications go only to the real author');
$mayor->get('public/my_reports.php');
check($mayor->contains('Mayor only report'), 'Author still sees their report');

// Legacy reports with no user_id are still found by name for their author.
TestEnv::$pdo->prepare("INSERT INTO reports (title, body, status, submitted_by_name, report_type) VALUES ('Legacy', 'old', 'submitted', 'Jordan Lee', 'incident')")->execute();
$mayor->get('public/my_reports.php');
check($mayor->contains('Legacy'), 'Legacy name-only reports remain visible');

// Admin sees a warning about duplicate names.
$admin = (new Browser())->login(TestEnv::user('Ada Admin', 'admin', ''));
$admin->get('public/manage_roles.php');
check($admin->contains('More than one account is named Jordan Lee'), 'Admin is warned about duplicate-name accounts');

// Reproduction 2: a red team member who also plays an agency role was bounced
// from Submit Report to the dashboard and could not file for that role.
$red = TestEnv::user('Riley Reviewer', 'red_team', 'Red Team 1');
$admin->get('public/manage_roles.php');
$admin->post('public/manage_roles.php', ['action' => 'update_role', 'id' => $red['id'], 'role' => 'red_team', 'position' => 'Red Team 1', 'additional_positions' => ['NY Senator']]);
check(TestEnv::scalar('SELECT position FROM user_positions WHERE user_id = ?', [$red['id']]) === 'NY Senator', 'Admin can give an account an additional role');
$r = (new Browser())->login($red);
$r->get('public/submit_report.php');
check($r->status === 200 && $r->contains('name="title"'), 'Red team member with an agency role can open Submit Report');
check($r->contains('Submit Report') && $r->contains('My Reports'), 'Their navigation includes Submit Report and My Reports');
$r->post('public/submit_report.php', ['title' => 'Senate response', 'body' => 'Hearing scheduled', 'save_mode' => 'submit', 'submission_token' => $r->field('submission_token'), 'submitting_as' => 'Red Team 1']);
$row = TestEnv::rows('SELECT submitter_position, submitter_sector FROM reports WHERE user_id = ?', [$red['id']])[0] ?? [];
check(($row['submitter_position'] ?? '') === 'NY Senator', 'Red team cannot file as their Red Team position; report is filed as the agency role');
$r->get('public/chat.php?channel=red_team_ops');
check($r->contains('Red Team Only'), 'They keep red team chat access');

// A red team member with no agency role still cannot file incident reports.
$pureRed = (new Browser())->login(TestEnv::user('Pat Pure', 'red_team', 'Red Team 2'));
$pureRed->get('public/submit_report.php');
check($pureRed->status === 403 && !$pureRed->contains('name="title"'), 'Red team without an agency role cannot file incident reports');

// A student covering two positions picks which one a report is filed under and
// can use both sectors' chat channels.
$dual = TestEnv::user('Dana Dual', 'student', 'Mayor');
setUserAdditionalPositions(TestEnv::$pdo, $dual['id'], 'Mayor', ['NY Governor']);
$d = (new Browser())->login($dual);
$d->get('public/submit_report.php');
check($d->contains('Submitting as') && $d->contains('value="NY Governor"'), 'Two-role student sees a Submitting as choice');
$d->post('public/submit_report.php', ['title' => 'State update', 'body' => 'Governor statement', 'save_mode' => 'submit', 'submission_token' => $d->field('submission_token'), 'submitting_as' => 'NY Governor']);
$row = TestEnv::rows('SELECT submitter_position, submitter_sector FROM reports WHERE user_id = ?', [$dual['id']])[0] ?? [];
check(($row['submitter_position'] ?? '') === 'NY Governor' && ($row['submitter_sector'] ?? '') === 'State', 'Report records the chosen role and its sector');
$d->get('public/chat.php?channel=state');
check($d->contains('State channel'), 'Second role\'s sector channel is accessible');
$d->get('public/chat.php?channel=local_city');
check($d->contains('Local / City channel'), 'First role\'s sector channel is still accessible');
$d->get('public/chat.php?channel=federal');
check(!$d->contains('Federal channel'), 'Other sectors stay closed');

// Renaming a position updates additional-role holders too.
manageSimulationPosition(TestEnv::$pdo, ['id' => 1, 'full_name' => 'Admin', 'role' => 'admin'], 'save', (int)TestEnv::scalar("SELECT id FROM simulation_positions WHERE name = 'NY Governor'"), 'Governor of New York', 'state');
check(TestEnv::scalar('SELECT position FROM user_positions WHERE user_id = ?', [$dual['id']]) === 'Governor of New York', 'Position rename carries additional roles');

done('two_roles');
