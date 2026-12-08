<?php
// Step 8: red team members submit daily reflections and the AAR like everyone
// else, are attributed and exported correctly, and keep reviewer permissions
// separate from submitter permissions.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();
$pdo = TestEnv::$pdo;

$red = TestEnv::user('Rae Red', 'red_team', 'Red Team 1');
$red2 = TestEnv::user('Rex Reviewer', 'red_team', 'Red Team 2');
$student = TestEnv::user('Sam Student', 'student', 'Mayor');
$admin = TestEnv::user('Ada Admin', 'admin', '');
$r = (new Browser())->login($red);
$s = (new Browser())->login($student);
$ad = (new Browser())->login($admin);

// --- Daily reflection: available without any agency or sector role.
$r->get('public/home.php');
check($r->contains('Daily Reflection') && $r->contains('Your Submissions') && $r->contains('Day 1 Reflection'), 'Red team sees reflection links and a submissions panel');
$r->get('public/reflection.php');
check($r->status === 200 && $r->contains(htmlspecialchars(dailyReflectionPrompt())) && $r->contains('Red team: your review and challenge work'), 'Red team can open the reflection with a red-team note');
check($r->contains('data-autosave="reflection:day:1"'), 'Reflection autosaves for red team');
$r->post('public/reflection.php', ['reflection_day' => 1, 'response' => 'Reviewed six reports; pushed EMS on evidence.']);
$reflection = dailyReflectionForDay($pdo, $red['id'], 1);
check($reflection !== null && $reflection['noticed'] === 'Reviewed six reports; pushed EMS on evidence.', 'Red team reflection is saved and attributed');
check(hasStudentTaskEvent($pdo, $red['id'], 'reflection_submitted', 1), 'Completion is tracked for red team');

// --- Reminders and the daily login point include red team.
$ad->get('public/simulation_control.php');
$ad->post('public/simulation_control.php', ['action' => 'advance_day']);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'reminder'", [$red['id']]) === 1, 'Red team gets the reflection reminder');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM point_events WHERE user_id = ? AND event_type = 'login'", [$red['id']]) === 1, 'Red team gets the once-per-day login point');

// --- AAR: day 5 only, red-team variant questions, drafts autosave, attribution.
$r->get('public/submit_report.php?aar=1');
check($r->status === 403 && $r->contains('available on simulation Day 5'), 'AAR waits for Day 5 (same as students)');
setSimulationSetting($pdo, 'current_day', '5');
$r->get('public/submit_report.php?aar=1');
check($r->status === 200 && $r->contains('name="title"'), 'Red team can open the AAR form on Day 5');
foreach (afterActionReportQuestions(true) as $question) {
    check($r->contains(htmlspecialchars($question)), 'AAR shows: ' . substr($question, 0, 40));
}
check($r->contains('data-autosave="report:new:aar:0"'), 'AAR drafts autosave');
check($r->contains('Collaborating roles (optional)') && !$r->contains('Submitting as'), 'Role-specific fields are optional / hidden for the AAR');
$r->post('public/submit_report.php?aar=1', ['aar' => 1, 'title' => 'Red team AAR', 'body' => 'Draft assessment', 'save_mode' => 'draft', 'submission_token' => $r->field('submission_token')]);
$aar = TestEnv::rows("SELECT * FROM reports WHERE user_id = ? AND report_type = 'aar'", [$red['id']])[0] ?? null;
check($aar !== null && $aar['status'] === 'draft', 'Red team AAR draft saved');
$r->get('public/edit_report.php?id=' . $aar['id']);
check($r->status === 200, 'Red team can edit their own AAR');
$r->post('public/edit_report.php', ['id' => $aar['id'], 'base_hash' => $r->field('base_hash'), 'title' => 'Red team AAR', 'body' => 'Final assessment', 'save_mode' => 'submit']);
$aar = TestEnv::rows('SELECT * FROM reports WHERE id = ?', [$aar['id']])[0];
check($aar['status'] === 'submitted', 'Red team AAR submitted');
check($aar['submitter_role'] === 'Red Team' && $aar['submitter_position'] === 'Red Team 1' && $aar['submitter_sector'] === 'Red Team', 'AAR is attributed to the red team (not a made-up agency or sector)');
check((int)$aar['deadline_id'] === (int)afterActionReportDeadline($pdo)['id'], 'AAR is linked to the AAR deadline');
$r->get('public/my_reports.php');
check($r->contains('Red team AAR'), 'Red team sees their AAR in My Reports');

// --- Instructor views and exports include red team, filterable.
$ad->get('public/debrief_export.php?dataset=reports');
$exportRows = array_map(static fn($line) => str_getcsv($line, ',', '"', '\\'), array_filter(explode("\n", $ad->body)));
$header = $exportRows[0] ?? [];
$aarRow = array_values(array_filter($exportRows, static fn($row) => ($row[1] ?? '') === 'Red team AAR'))[0] ?? [];
check(end($header) === 'participant_group' && end($aarRow) === 'Red Team' && ($aarRow[array_search('submitter_role', $header, true)] ?? '') === 'Red Team', 'Reports export includes the red team AAR, attributed to the red team');
$s->get('public/submit_report.php');
$s->post('public/submit_report.php', ['title' => 'Student report', 'body' => 'Body', 'save_mode' => 'submit', 'submission_token' => $s->field('submission_token')]);
$ad->get('public/debrief_export.php?dataset=reports&group=red_team');
check(str_contains($ad->body, 'Red team AAR') && !str_contains($ad->body, 'Student report'), 'Reports export can be filtered to red team');
$ad->get('public/debrief_export.php?dataset=student_reflections&group=red_team');
check(str_contains($ad->body, 'Reviewed six reports') && str_contains($ad->body, 'Red Team'), 'Reflections export includes red team, filterable');
$ad->get('public/debrief_export.php?dataset=student_reflections&group=student');
check(!str_contains($ad->body, 'Reviewed six reports'), 'Student-only filter excludes red team');
$ad->get('public/debrief_dashboard.php?group=red_team');
check($ad->contains('Red team submissions') && $ad->contains('Rae Red') && $ad->contains('After Action Report'), 'Debrief dashboard lists red team reflections and AARs');

// --- Reviewer permissions stay separate from submitter permissions.
$r->get('public/red_team_queue.php');
$r->post('public/red_team_queue.php', ['action' => 'quick_review', 'report_id' => $aar['id'], 'status' => 'accepted', 'preset' => 'solid']);
check($r->contains('cannot review your own submission') && TestEnv::scalar('SELECT status FROM reports WHERE id = ?', [$aar['id']]) === 'submitted', 'Red team cannot accept their own AAR');
$r->post('public/review_reports.php', ['id' => $aar['id'], 'status' => 'accepted']);
check($r->status === 403, 'Review page also refuses self-review');
// Red team AARs go to instructors only: another red team member is refused too.
$r2 = (new Browser())->login($red2);
$r2->get('public/red_team_queue.php');
check($r2->contains('Red team AARs are reviewed by instructors only'), 'Queue shows other red team members a note instead of a review form for a red team AAR');
$r2->post('public/red_team_queue.php', ['action' => 'quick_review', 'report_id' => $aar['id'], 'status' => 'accepted', 'preset' => 'solid']);
check($r2->contains('reviewed by instructors only') && TestEnv::scalar('SELECT status FROM reports WHERE id = ?', [$aar['id']]) === 'submitted', 'Another red team member cannot accept a red team AAR');
$r2->post('public/review_reports.php', ['id' => $aar['id'], 'status' => 'accepted']);
check($r2->status === 403 && TestEnv::scalar('SELECT status FROM reports WHERE id = ?', [$aar['id']]) === 'submitted', 'Review page refuses red team peer review of an AAR');
$r2->get('public/report_feedback.php?report_id=' . $aar['id']);
$r2->post('public/report_feedback.php?report_id=' . $aar['id'], ['report_id' => $aar['id'], 'feedback' => 'Peer note', 'status' => 'accepted']);
check((int)TestEnv::scalar('SELECT COUNT(*) FROM report_feedback WHERE report_id = ?', [$aar['id']]) === 0 && TestEnv::scalar('SELECT status FROM reports WHERE id = ?', [$aar['id']]) === 'submitted', 'Detailed feedback page refuses red team peer review of an AAR');
$ad->get('public/red_team_queue.php');
$ad->post('public/red_team_queue.php', ['action' => 'bulk_assign', 'report_ids' => [$aar['id']], 'reviewer_id' => $red2['id']]);
check(TestEnv::scalar('SELECT assigned_reviewer_id FROM reports WHERE id = ?', [$aar['id']]) === null && $ad->contains('cannot review the selected report'), 'A red team AAR cannot be assigned to a red team reviewer');
$ad->post('public/red_team_queue.php', ['action' => 'quick_review', 'report_id' => $aar['id'], 'status' => 'accepted', 'preset' => 'solid']);
check(TestEnv::scalar('SELECT status FROM reports WHERE id = ?', [$aar['id']]) === 'accepted', 'An instructor can accept a red team AAR');
$ad->get('public/report_feedback.php?report_id=' . $aar['id']);
$ad->post('public/report_feedback.php?report_id=' . $aar['id'], ['report_id' => $aar['id'], 'feedback' => 'Instructor note', 'status' => 'accepted']);
check((int)TestEnv::scalar('SELECT COUNT(*) FROM report_feedback WHERE report_id = ?', [$aar['id']]) === 1, 'An instructor can leave detailed feedback on a red team AAR');
$studentReportId = (int)TestEnv::scalar("SELECT id FROM reports WHERE title = 'Student report'");
$r->get('public/red_team_queue.php');
$r->post('public/red_team_queue.php', ['action' => 'quick_review', 'report_id' => $studentReportId, 'status' => 'needs_revision', 'preset' => 'solid', 'feedback' => 'More evidence']);
check(TestEnv::scalar('SELECT status FROM reports WHERE id = ?', [$studentReportId]) === 'needs_revision', 'Red team keeps reviewing other students\' reports');

// --- Red team still cannot edit or submit other roles' incident reports.
$r->get('public/submit_report.php');
check($r->status === 403 && !$r->contains('name="title"'), 'Red team cannot open an incident report form');
$r->post('public/submit_report.php', ['title' => 'Sneaky', 'body' => 'x', 'save_mode' => 'submit', 'submission_token' => newSubmissionToken(), 'csrf_token' => $r->csrf()]);
check((int)TestEnv::scalar("SELECT COUNT(*) FROM reports WHERE title = 'Sneaky'") === 0, 'Red team cannot submit an incident report by posting directly');
setSimulationSetting($pdo, 'feature_collaborative_editing', '1');
addDirectReportCollaborator($pdo, $studentReportId, $red['id'], $student);
$r->get('public/edit_report.php?id=' . $studentReportId);
check($r->status === 404, 'Red team cannot edit a student\'s incident report, even when tagged with collaborative editing on');
$r->post('public/edit_report.php', ['id' => $studentReportId, 'title' => 'Changed', 'body' => 'Changed', 'save_mode' => 'submit']);
check(TestEnv::scalar('SELECT title FROM reports WHERE id = ?', [$studentReportId]) === 'Student report', 'Posting an edit to another role\'s report changes nothing');

// --- Instructor alert counts red team members missing the AAR.
setSimulationSetting($pdo, 'current_day', '5');
$pdo->prepare('UPDATE submission_deadlines SET due_time = ? WHERE id = ?')->execute(['00:00:01', afterActionReportDeadline($pdo)['id']]);
generateInstructorAlerts($pdo);
$body = (string)TestEnv::scalar("SELECT body FROM instructor_alerts WHERE alert_type = 'deadline_missed'");
check(str_contains($body, '2 active students have not submitted'), 'Missing-AAR alert counts red team members too (Rex and Sam)');

done('red_team_submissions');
