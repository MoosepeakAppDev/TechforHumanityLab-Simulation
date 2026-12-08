<?php
// Step 4: report visibility for collaborators, My Incidents by role, the
// incident page and the sticky incident panel while writing.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();
$pdo = TestEnv::$pdo;

$author = TestEnv::user('Avery Author', 'student', 'Mayor');
$partner = TestEnv::user('Parker Partner', 'student', 'EMS');
$outsider = TestEnv::user('Olly Outsider', 'student', 'NY Governor');
$admin = TestEnv::user('Ada Admin', 'admin', '');
$pdo->prepare("INSERT INTO news_items (headline, body, release_day) VALUES ('Bridge closed', 'Article body', 1)")->execute();
$newsId = (int)$pdo->lastInsertId();
$bridge = TestEnv::inject('Bridge fire', ['required_positions' => 'Mayor; EMS', 'news_item_id' => $newsId, 'document_url' => 'https://example.org/sitrep.pdf']);
$open = TestEnv::inject('Open call');
$stateOnly = TestEnv::inject('State matter', ['required_positions' => 'NY Governor']);
$future = TestEnv::inject('Tomorrow', ['required_positions' => 'EMS', 'release_day' => 2]);

$a = (new Browser())->login($author);
$p = (new Browser())->login($partner);
$o = (new Browser())->login($outsider);

// --- Collaborators can see reports they did not submit.
$a->get('public/submit_report.php?inject_id=' . $bridge);
$a->post('public/submit_report.php?inject_id=' . $bridge, ['title' => 'Bridge response', 'body' => 'Closing lanes', 'save_mode' => 'draft', 'submission_token' => $a->field('submission_token'), 'inject_id' => $bridge, 'linked_inject_ids' => [$bridge], 'collaborated_roles' => ['EMS']]);
$reportId = (int)TestEnv::scalar("SELECT id FROM reports WHERE title = 'Bridge response'");
$p->get('public/my_reports.php');
check($p->contains('Bridge response') && $p->contains('You are tagged') && $p->contains('Draft'), 'Tagged collaborator sees the report and its status in My Reports');
check(!$p->contains('edit_report.php?id=' . $reportId), 'Collaborator is not offered the author\'s edit link');
$p->get('public/my_reports.php?scope=tagged');
check($p->contains('Bridge response'), 'Tagged filter');
$p->get('public/my_reports.php?scope=authored');
check(!$p->contains('Bridge response'), 'Authored filter excludes tagged reports');
$p->get('public/report_view.php?id=' . $reportId);
check($p->status === 200 && $p->contains('Closing lanes'), 'Collaborator can open the report');
$p->get('public/edit_report.php?id=' . $reportId);
check($p->status === 404, 'Collaborator cannot edit it (without collaborative editing)');
$o->get('public/report_view.php?id=' . $reportId);
check($o->contains('Report Not Available'), 'Untagged students still cannot see drafts');
$o->get('public/my_reports.php');
check(!$o->contains('Bridge response'), 'Untagged students do not get it in My Reports');
$a->get('public/my_reports.php');
check($a->contains('Bridge response') && $a->contains('Written by you') && $a->contains('edit_report.php?id=' . $reportId), 'Author sees and can edit');

// --- My Incidents filters by the user's role and links supporting material.
$p->get('public/my_incidents.php');
preg_match('/<section aria-labelledby="mine-heading">.*?<\/section>/s', $p->body, $mine);
check(str_contains($mine[0] ?? '', 'Bridge fire') && !str_contains($mine[0] ?? '', 'State matter'), 'Needs your role lists incidents requiring the user\'s role');
check(!$p->contains('Tomorrow'), 'Unreleased incidents are excluded');
preg_match('/<section aria-labelledby="open-heading">.*?<\/section>/s', $p->body, $openSection);
check(str_contains($openSection[0] ?? '', 'Open call'), 'Incidents with no required role are open to all');
check($p->contains('Supporting article: Bridge closed') && $p->contains('news_article.php?id=' . $newsId), 'Incident links to its supporting article');
check($p->contains('href="https://example.org/sitrep.pdf"'), 'Incident links to its supporting document');
check($p->contains('You have a draft for this incident'), 'Shows when the user already has a report on the incident');
$o->get('public/my_incidents.php');
preg_match('/<section aria-labelledby="mine-heading">.*?<\/section>/s', $o->body, $mine);
check(str_contains($mine[0] ?? '', 'State matter') && !str_contains($mine[0] ?? '', 'Bridge fire'), 'Each student sees their own role\'s incidents');

// --- Incident page.
$p->get('public/incident.php?id=' . $bridge);
check($p->status === 200 && $p->contains('Required collaborators') && $p->contains('Avery Author') && $p->contains('Your role'), 'Incident page shows required roles, holders and the user\'s own role');
check($p->contains('Bridge response'), 'Incident page lists reports the user can see');
$o->get('public/incident.php?id=' . $bridge);
check(!$o->contains('Bridge response'), 'Incident page hides reports the user cannot see');
$o->get('public/incident.php?id=' . $future);
check($o->status === 404, 'Unreleased incidents are not viewable');
$adminBrowser = (new Browser())->login($admin);
$adminBrowser->get('public/incident.php?id=' . $future);
check($adminBrowser->status === 200, 'Instructors can preview unreleased incidents');

// --- Sticky incident panel while writing.
$a->get('public/submit_report.php?inject_id=' . $bridge);
check($a->contains('class="report-workspace has-panel"') && $a->contains('class="incident-panel"'), 'Report editor shows the incident panel');
check($a->contains('Bridge fire description') && $a->contains('data-required-position="EMS"'), 'Panel keeps the summary and required collaborators visible');
$a->get('public/edit_report.php?id=' . $reportId);
check($a->contains('class="incident-panel"'), 'Panel also appears when editing a linked report');
$a->get('public/submit_report.php');
check(!$a->contains('class="incident-panel"'), 'No panel when the report is not for an incident');

// --- Instructors can set required roles, article and document.
$adminBrowser->get('public/post_inject.php');
$adminBrowser->post('public/post_inject.php', ['action' => 'update', 'inject_id' => $open, 'title' => 'Open call', 'description' => 'Updated', 'location' => 'New York, NY', 'latitude' => '40.7', 'longitude' => '-74', 'release_day' => 1, 'required_positions' => ['EMS', 'Not a real role'], 'news_item_id' => $newsId, 'document_url' => 'javascript:alert(1)']);
check($adminBrowser->contains('Supporting documents must be'), 'Unsafe document links are rejected');
$adminBrowser->post('public/post_inject.php', ['action' => 'update', 'inject_id' => $open, 'title' => 'Open call', 'description' => 'Updated', 'location' => 'New York, NY', 'latitude' => '40.7', 'longitude' => '-74', 'release_day' => 1, 'required_positions' => ['EMS', 'Not a real role'], 'news_item_id' => $newsId, 'document_url' => '']);
check(TestEnv::scalar('SELECT required_positions FROM map_injects WHERE id = ?', [$open]) === 'EMS' && (int)TestEnv::scalar('SELECT news_item_id FROM map_injects WHERE id = ?', [$open]) === $newsId, 'Required roles (validated) and article are saved');

done('visibility');
