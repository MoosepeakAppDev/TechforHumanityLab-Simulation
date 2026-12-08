<?php
// Step 6: collaborators and in-person coordination are credited; credits are
// once per report; the rules page matches the code.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();
$pdo = TestEnv::$pdo;

$author = TestEnv::user('Avery Author', 'student', 'Mayor');
$partner = TestEnv::user('Parker Partner', 'student', 'EMS');
$huddle = TestEnv::user('Hana Huddle', 'student', 'NY Governor');
$red = TestEnv::user('Rae Red', 'red_team', 'Red Team 1');
$points = fn($user, $type) => (int)TestEnv::scalar('SELECT COALESCE(SUM(points), 0) FROM point_events WHERE user_id = ? AND event_type = ?', [$user['id'], $type]);
$a = (new Browser())->login($author);

// Before: only the typist scored. Now tagged and in-person contributors are credited on submit.
$a->get('public/submit_report.php');
check($a->contains('In-person coordination') && $a->contains('name="coordination_user_ids[]"'), 'Report form lets the author log in-person coordination');
$a->post('public/submit_report.php', ['title' => 'Joint plan', 'body' => 'Agreed', 'save_mode' => 'draft', 'submission_token' => $a->field('submission_token'),
    'collaborated_roles' => ['EMS'], 'coordination_user_ids' => [$huddle['id']], 'coordination_note' => 'Morning huddle']);
check($points($partner, 'report_collaborator') === 0 && $points($huddle, 'in_person_coordination') === 0, 'No credit while the report is a draft');
$reportId = (int)TestEnv::scalar("SELECT id FROM reports WHERE title = 'Joint plan'");
$a->get('public/edit_report.php?id=' . $reportId);
check(preg_match('/value="' . $huddle['id'] . '" selected/', $a->body) === 1 && $a->contains('Morning huddle'), 'Logged coordination is shown when editing');
$a->post('public/edit_report.php', ['id' => $reportId, 'base_hash' => $a->field('base_hash'), 'title' => 'Joint plan', 'body' => 'Agreed', 'save_mode' => 'submit',
    'collaborated_roles' => ['EMS'], 'coordination_user_ids' => [$huddle['id']], 'coordination_note' => 'Morning huddle']);
check($points($partner, 'report_collaborator') === 1, 'Tagged collaborator earns collaborator credit on submit');
check($points($huddle, 'in_person_coordination') === 1, 'In-person participant earns coordination credit');
check($points($author, 'in_person_coordination') === 1, 'Author earns coordination credit too');

// Editing again never double-counts.
for ($i = 0; $i < 2; $i++) {
    $a->get('public/edit_report.php?id=' . $reportId);
    $a->post('public/edit_report.php', ['id' => $reportId, 'base_hash' => $a->field('base_hash'), 'title' => 'Joint plan', 'body' => 'Agreed ' . $i, 'save_mode' => 'submit',
        'collaborated_roles' => ['EMS'], 'coordination_user_ids' => [$huddle['id']], 'coordination_note' => 'Morning huddle']);
}
check($points($partner, 'report_collaborator') === 1 && $points($huddle, 'in_person_coordination') === 1 && $points($author, 'in_person_coordination') === 1, 'Credits are once per report');

// Changing only the coordination log is saved (not treated as an unchanged re-save).
$a->get('public/edit_report.php?id=' . $reportId);
$a->post('public/edit_report.php', ['id' => $reportId, 'base_hash' => $a->field('base_hash'), 'title' => 'Joint plan', 'body' => 'Agreed 1', 'save_mode' => 'submit',
    'collaborated_roles' => ['EMS'], 'coordination_user_ids' => [$huddle['id'], $red['id']], 'coordination_note' => 'Morning huddle']);
check($points($red, 'in_person_coordination') === 1, 'Adding a coordination participant later credits them');

// Direct tag from the directory on a submitted report credits too.
$late = TestEnv::user('Lee Late', 'student', 'FEMA Administrator');
$a->get('public/tag_collaborator.php?user_id=' . $late['id']);
$a->post('public/tag_collaborator.php', ['user_id' => $late['id'], 'report_id' => $reportId, 'action' => 'tag']);
check($points($late, 'report_collaborator') === 1, 'Directly tagged collaborators are credited');

// Reviewers see the coordination log.
$r = (new Browser())->login($red);
$r->get('public/report_view.php?id=' . $reportId);
check($r->contains('Coordinated in person with:') && $r->contains('Hana Huddle (NY Governor)') && $r->contains('Morning huddle'), 'Report shows the in-person log to reviewers');

// Existing values are unchanged.
check(pointValue('login') === 1 && pointValue('report_submitted') === 1 && pointValue('chat_message') === 1 && pointValue('private_message_sent') === 1, 'Existing point values unchanged');

// The rules page lists every active rule with its value.
$a->get('public/points.php');
foreach (pointRules() as $rule) {
    check($a->contains(htmlspecialchars($rule['label'])), 'Rules page lists: ' . $rule['label']);
}
check($a->contains('Your total:'), 'Rules page shows the student\'s own total');
$a->get('public/home.php');
check($a->contains('How points work'), 'Dashboard links to the rules');

done('points');
