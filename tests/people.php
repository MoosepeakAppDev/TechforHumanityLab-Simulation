<?php
// Step 3: personnel directory, presence, vacant roles, avatars, photo prompt,
// and message/tag actions from the directory.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();
$pdo = TestEnv::$pdo;

$mayor = TestEnv::user('Morgan Mayor', 'student', 'Mayor');
$ems = TestEnv::user('Eli Ems', 'student', 'EMS');
$dual = TestEnv::user('Dana Dual', 'student', 'Police Chief NYPD');
setUserAdditionalPositions($pdo, $dual['id'], 'Police Chief NYPD', ['Chief, Fire Department of New York']);
$away = TestEnv::user('Ari Away', 'student', 'FEMA Administrator');
$red = TestEnv::user('Rae Red', 'red_team', 'Red Team 1');
$admin = TestEnv::user('Ada Admin', 'admin', 'System Administrator');

$m = (new Browser())->login($mayor);
(new Browser())->login($ems);
$pdo->prepare('UPDATE users SET last_seen_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = ?')->execute([$away['id']]);
$pdo->prepare('UPDATE users SET last_seen_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = ?')->execute([$ems['id']]);

$section = function (Browser $b, string $position): string {
    $id = 'role-' . md5($position);
    return preg_match('/<section[^>]*aria-labelledby="' . $id . '".*?<\/section>/s', $b->body, $mm) ? $mm[0] : '';
};

$m->get('public/role_directory.php');
check($m->status === 200, 'Directory loads');
$mayorRow = $section($m, 'Mayor');
check(str_contains($mayorRow, 'Morgan Mayor') && str_contains($mayorRow, 'Active now') && str_contains($mayorRow, 'Local / City'), 'Shows occupant, presence and sector');
check(str_contains($section($m, 'EMS'), 'Present today'), 'Someone seen earlier today is present today');
check(str_contains($section($m, 'FEMA Administrator'), 'Not seen today'), 'Someone not seen today is marked away');
check(str_contains($section($m, 'NY Governor'), 'Vacant role'), 'Unfilled roles are flagged vacant');
check(str_contains($section($m, 'Chief, Fire Department of New York'), 'Dana Dual') && str_contains($section($m, 'Chief, Fire Department of New York'), 'also holds this role'), 'Additional roles are listed');
check(str_contains($section($m, 'Red Team 1'), 'Red Team</span>'), 'Red team positions show the Red Team sector');
$instructorRow = $section($m, 'Instructors');
check(str_contains($instructorRow, 'Ada Admin') && str_contains($instructorRow, '>Instructor</small>') && str_contains($instructorRow, 'aria-label="Message Ada Admin"'), 'Instructors are listed in their own group with a Message action');
check(!str_contains($instructorRow, 'tag_collaborator.php'), 'Instructors cannot be tagged on reports');
check($section($m, 'System Administrator') === '' && substr_count($m->body, 'Ada Admin') === substr_count($instructorRow, 'Ada Admin'), 'Instructors are not listed as simulation role holders');
check(preg_match('/<span>Roles<\/span><strong>(\d+)<\/strong>/', $m->body, $roleCount) && (int)$roleCount[1] === count(simulationPositions($pdo)), 'The Instructors group is not counted as a role');
check($m->contains('aria-label="Message Eli Ems"') && $m->contains('tag_collaborator.php?user_id=' . $ems['id']), 'Message and Tag on report actions are offered');
check(str_contains($mayorRow, 'This is you.') && !str_contains($mayorRow, 'aria-label="Message Morgan Mayor"'), 'No actions on your own entry');
check(str_contains($mayorRow, 'class="avatar avatar-md avatar-initials"') && str_contains($mayorRow, '>MM<'), 'Default avatar shows initials');

// Filters.
$m->get('public/role_directory.php?q=eli');
check($m->contains('Eli Ems') && !$m->contains('Morgan Mayor'), 'Search by name');
$m->get('public/role_directory.php?q=governor');
check($m->contains('NY Governor') && !$m->contains('>EMS<'), 'Search by role');
$m->get('public/role_directory.php?sector=Federal');
check($m->contains('FEMA Administrator') && !$m->contains('Morgan Mayor'), 'Filter by sector');
$m->get('public/role_directory.php?presence=today');
check($m->contains('Eli Ems') && $m->contains('Morgan Mayor') && !$m->contains('Ari Away'), 'Filter to people present today');
$m->get('public/role_directory.php?presence=active');
check($m->contains('Morgan Mayor') && !$m->contains('Eli Ems'), 'Filter to recently active people');
$m->get('public/role_directory.php?filled=1');
check(!$m->contains('Vacant role') && $m->contains('Morgan Mayor'), 'Show only filled roles');

// Tag on report from the directory: tag on an existing report, or start a new one.
$m->get('public/submit_report.php');
$m->post('public/submit_report.php', ['title' => 'Evacuation', 'body' => 'Zones A and B', 'save_mode' => 'submit', 'submission_token' => $m->field('submission_token')]);
$reportId = (int)TestEnv::scalar("SELECT id FROM reports WHERE title = 'Evacuation'");
$m->get('public/tag_collaborator.php?user_id=' . $ems['id']);
check($m->contains('Evacuation') && $m->contains('Tag Eli Ems'), 'Tag page lists my reports');
$m->post('public/tag_collaborator.php', ['user_id' => $ems['id'], 'report_id' => $reportId, 'action' => 'tag']);
check($m->contains('has been notified'), 'Tagging confirms');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM report_collaborators WHERE report_id = ? AND user_id = ? AND source = 'direct'", [$reportId, $ems['id']]) === 1, 'Direct tag stored');
check((int)TestEnv::scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'collaborator'", [$ems['id']]) === 1, 'Tagged person is notified');
$m->get('public/report_view.php?id=' . $reportId);
check($m->contains('Tagged people:') && $m->contains('Eli Ems · EMS'), 'Report shows tagged people');
$m->get('public/edit_report.php?id=' . $reportId);
$m->post('public/edit_report.php', ['id' => $reportId, 'title' => 'Evacuation', 'body' => 'Zones A, B and C', 'save_mode' => 'submit']);
check((int)TestEnv::scalar('SELECT COUNT(*) FROM report_collaborators WHERE report_id = ? AND user_id = ?', [$reportId, $ems['id']]) === 1, 'Direct tags survive edits that change role tags');
$m->get('public/tag_collaborator.php?user_id=' . $ems['id']);
$m->post('public/tag_collaborator.php', ['user_id' => $ems['id'], 'report_id' => $reportId, 'action' => 'untag']);
check((int)TestEnv::scalar('SELECT COUNT(*) FROM report_collaborators WHERE report_id = ? AND user_id = ?', [$reportId, $ems['id']]) === 0, 'Direct tag can be removed');
$m->get('public/submit_report.php?collaborator_id=' . $ems['id']);
check(preg_match('/value="EMS" checked/', $m->body) === 1, 'New report from the directory pre-tags the person');
$other = (new Browser())->login($away);
$other->get('public/tag_collaborator.php?user_id=' . $ems['id']);
$other->post('public/tag_collaborator.php', ['user_id' => $ems['id'], 'report_id' => $reportId, 'action' => 'tag']);
check($other->contains('only tag people on your own reports'), 'Cannot tag people on someone else\'s report');
$rr = (new Browser())->login($red);
$rr->get('public/tag_collaborator.php?user_id=' . $ems['id']);
check($rr->status === 404, 'Red team without an agency role cannot tag on reports');

// Photo prompt on first login, dismissable, and gone after uploading a photo.
$m->get('public/home.php');
check($m->contains('Add a profile photo'), 'Prompt shown to users without a photo');
$m->post('public/profile_edit.php', ['action' => 'dismiss_photo_prompt', 'return_to' => 'public/news.php']);
check(str_contains((string)$m->location, 'public/news.php'), 'Dismissing returns to the page');
$m->get('public/home.php');
check(!$m->contains('Add a profile photo'), 'Prompt stays dismissed');
$e = (new Browser())->login($ems);
$png = TestEnv::$tmp . '/photo.png';
$image = imagecreatetruecolor(8, 8);
imagepng($image, $png);
$ch = curl_init('http://127.0.0.1:' . TestEnv::$port . '/public/profile_edit.php');
$jar = (new ReflectionProperty(Browser::class, 'jar'))->getValue($e);
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
    CURLOPT_POSTFIELDS => ['csrf_token' => $e->csrf(), 'bio' => '', 'location' => '', 'profile_image' => new CURLFile($png, 'image/png', 'me.png')]]);
curl_exec($ch);
$path = (string)TestEnv::scalar('SELECT profile_image_path FROM users WHERE id = ?', [$ems['id']]);
check(str_starts_with($path, 'assets/uploads/profile-pictures/'), 'Photo upload is stored');
$e->get('public/home.php');
check(!$e->contains('Add a profile photo'), 'No prompt once a photo exists');
$m->get('public/role_directory.php?q=eli');
check($m->contains('class="avatar avatar-md" src="/' . $path . '"') && $m->contains('alt=""'), 'Directory shows the uploaded photo');
@unlink(TestEnv::$root . '/' . $path);

done('people');
