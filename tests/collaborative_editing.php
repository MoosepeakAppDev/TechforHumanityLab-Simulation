<?php
// Step 5.2: collaborative report editing behind a feature flag, with
// "X is editing" presence and no silent overwrites.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();
$pdo = TestEnv::$pdo;

$author = TestEnv::user('Avery Author', 'student', 'Mayor');
$partner = TestEnv::user('Parker Partner', 'student', 'EMS');
$outsider = TestEnv::user('Olly Outsider', 'student', 'NY Governor');
$admin = TestEnv::user('Ada Admin', 'admin', '');
$a = (new Browser())->login($author);
$p = (new Browser())->login($partner);
$o = (new Browser())->login($outsider);
$ad = (new Browser())->login($admin);

$a->get('public/submit_report.php');
$a->post('public/submit_report.php', ['title' => 'Shared plan', 'body' => 'v1', 'save_mode' => 'submit', 'submission_token' => $a->field('submission_token'), 'collaborated_roles' => ['EMS']]);
$id = (int)TestEnv::scalar("SELECT id FROM reports WHERE title = 'Shared plan'");

// Flag off (default): collaborators can read but not edit.
check(!collaborativeEditingEnabled($pdo), 'Collaborative editing is off by default');
$p->get('public/edit_report.php?id=' . $id);
check($p->status === 404, 'Collaborator cannot edit while the flag is off');

// Admin switches it on in the Control Center.
$ad->get('public/simulation_control.php');
$ad->post('public/simulation_control.php', ['action' => 'feature_flags', 'feature_collaborative_editing' => '1']);
check(collaborativeEditingEnabled($pdo) && $ad->contains('Feature settings saved.'), 'Admin can enable the flag');

$p->get('public/edit_report.php?id=' . $id);
check($p->status === 200 && $p->contains('as a tagged collaborator'), 'Tagged collaborator can open the editor');
$o->get('public/edit_report.php?id=' . $id);
check($o->status === 404, 'Untagged students still cannot edit');
$p->get('public/my_reports.php');
check($p->contains('Edit with author'), 'My Reports offers collaborators an edit link');

// Presence: each editor sees the other.
$a->get('public/edit_report.php?id=' . $id);
$p->json('POST', 'public/api/report_presence.php', ['report_id' => $id]);
$seen = $a->json('POST', 'public/api/report_presence.php', ['report_id' => $id]);
check($seen['editors'] === ['Parker Partner'], 'Author sees that the collaborator is editing');
$o->request('POST', 'public/api/report_presence.php', ['report_id' => $id, 'csrf_token' => $o->csrf()], ['X-Requested-With: fetch']);
check($o->status === 403, 'Presence API refuses people who cannot edit');

// Both open the form; the collaborator saves first.
$a->get('public/edit_report.php?id=' . $id);
$authorBase = $a->field('base_hash');
$p->get('public/edit_report.php?id=' . $id);
$p->post('public/edit_report.php', ['id' => $id, 'base_hash' => $p->field('base_hash'), 'title' => 'Shared plan', 'body' => 'v2 from partner', 'save_mode' => 'submit', 'collaborated_roles' => ['EMS']]);
check(TestEnv::scalar('SELECT body FROM reports WHERE id = ?', [$id]) === 'v2 from partner', 'Collaborator edit saved');
check(TestEnv::scalar('SELECT last_edited_by_name FROM reports WHERE id = ?', [$id]) === 'Parker Partner', 'Last editor recorded');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = 'Parker Partner edited your report'", [$author['id']]) === 1, 'Author is notified of the collaborator\'s edit');

// The author's stale form is not silently applied.
$a->post('public/edit_report.php', ['id' => $id, 'base_hash' => $authorBase, 'title' => 'Shared plan', 'body' => 'v2 from author', 'save_mode' => 'submit', 'collaborated_roles' => ['EMS']]);
check(TestEnv::scalar('SELECT body FROM reports WHERE id = ?', [$id]) === 'v2 from partner', 'Stale save does not overwrite the newer version');
check($a->contains('Parker Partner saved a newer version') && $a->contains('v2 from author') && $a->contains('Save anyway'), 'Author is warned and keeps their text');
$a->post('public/edit_report.php', ['id' => $id, 'base_hash' => $a->field('base_hash'), 'title' => 'Shared plan', 'body' => 'v2 from author', 'save_mode' => 'submit', 'collaborated_roles' => ['EMS']]);
check(TestEnv::scalar('SELECT body FROM reports WHERE id = ?', [$id]) === 'v2 from author', 'Confirming replaces it (last write wins, knowingly)');
check((int)TestEnv::scalar('SELECT COUNT(*) FROM report_versions WHERE report_id = ?', [$id]) === 2, 'Every save keeps a version, so nothing is lost');

// AARs stay individual even with the flag on.
setSimulationSetting($pdo, 'current_day', '5');
$a->get('public/submit_report.php?aar=1');
$a->post('public/submit_report.php?aar=1', ['aar' => 1, 'title' => 'My AAR', 'body' => 'Assessment', 'save_mode' => 'draft', 'submission_token' => $a->field('submission_token'), 'collaborated_roles' => ['EMS']]);
$aarId = (int)TestEnv::scalar("SELECT id FROM reports WHERE report_type = 'aar'");
$p->get('public/edit_report.php?id=' . $aarId);
check($p->status === 404, 'Collaborators cannot edit someone else\'s AAR');

// Turning the flag off removes collaborator edit access again.
$ad->get('public/simulation_control.php');
$ad->post('public/simulation_control.php', ['action' => 'feature_flags']);
$p->get('public/edit_report.php?id=' . $id);
check($p->status === 404, 'Flag off again: collaborator edit access removed');

done('collaborative_editing');
