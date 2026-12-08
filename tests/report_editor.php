<?php
// Step 7.1: basic report formatting and the private saved-notes area.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$student = TestEnv::user('Fran Format', 'student', 'Mayor');
$reviewer = TestEnv::user('Rae Red', 'red_team', 'Red Team 1');
$b = (new Browser())->login($student);

// Renderer: formatting subset, always escaped.
$html = renderReportText("## Situation\nFire on **bridge** and _smoke_.\n\n- Close lanes\n- Stage EMS\n\n1. First\n2. Second\n<img src=x onerror=alert(1)> snake_case_name");
check(str_contains($html, '<h4>Situation</h4>') && str_contains($html, '<strong>bridge</strong>') && str_contains($html, '<em>smoke</em>'), 'Headings, bold and italic render');
check(str_contains($html, '<ul><li>Close lanes</li><li>Stage EMS</li></ul>') && str_contains($html, '<ol><li>First</li><li>Second</li></ol>'), 'Bulleted and numbered lists render');
check(str_contains($html, '&lt;img src=x onerror=alert(1)&gt;') && !str_contains($html, '<img'), 'Markup in report text is escaped');
check(str_contains($html, 'snake_case_name'), 'Underscores inside words are left alone');
check(renderReportText("Line one\nLine two") === '<div class="report-text"><p>Line one<br>Line two</p></div>', 'Plain older reports keep their line breaks');
check(plainReportText("## Head\n**b** _i_\n- x") === "Head\nb i\n• x", 'Excerpts strip formatting markers');

// Editor has the toolbar hook and help text; formatted reports render for reviewers.
$b->get('public/submit_report.php');
check($b->contains('data-format-toolbar') && $b->contains('id="format-help"'), 'Report editor has the formatting toolbar and help');
$b->post('public/submit_report.php', ['title' => 'Formatted', 'body' => "## Actions\n- **Close** lanes", 'save_mode' => 'submit', 'submission_token' => $b->field('submission_token')]);
$id = (int)TestEnv::scalar("SELECT id FROM reports WHERE title = 'Formatted'");
$r = (new Browser())->login($reviewer);
$r->get('public/report_view.php?id=' . $id);
check($r->contains('<h4>Actions</h4>') && $r->contains('<li><strong>Close</strong> lanes</li>'), 'Reviewers see the formatting');
$r->get('public/review_reports.php');
check($r->contains('<strong>Close</strong>'), 'Review queue renders formatting');
$b->get('public/my_reports.php');
check($b->contains('Actions') && !$b->contains('## Actions'), 'My Reports excerpt hides markers');

// Saved notes: private, autosaved under the "notes" key and shown in the editor.
$b->get('public/submit_report.php');
check($b->contains('data-autosave="notes"') && $b->contains('Insert notes into report'), 'Editor shows the saved-notes area');
$b->json('POST', 'public/api/autosave.php', ['key' => 'notes', 'fields' => json_encode(['notes' => 'Huddle: EMS staffs shelter'])]);
$b->get('public/edit_report.php?id=' . $id);
check($b->contains('Huddle: EMS staffs shelter</textarea>'), 'Notes persist and appear in the edit view too');
$r->get('public/home.php');
check(!$r->contains('Huddle: EMS staffs shelter'), 'Notes are private to their author');

done('report_editor');
