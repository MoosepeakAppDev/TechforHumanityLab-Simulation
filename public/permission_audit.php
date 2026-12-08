<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

$roles = [
    'student' => 'Student',
    'red_team' => 'Red Team',
    'admin' => 'Administrator',
];
$areas = [
    ['Dashboard', 'Central simulation dashboard', ['student', 'red_team', 'admin'], 'public/home.php'],
    ['Scenario Briefing', 'Exercise briefing and public context', ['student', 'red_team', 'admin'], 'public/briefing.php'],
    ['News', 'Released news articles only', ['student', 'red_team', 'admin'], 'public/news.php'],
    ['Live Map', 'Released map incidents and incident flags', ['student', 'red_team', 'admin'], 'public/map_live.php'],
    ['Chat', 'General and authorized sector channels', ['student', 'red_team', 'admin'], 'public/chat.php'],
    ['Private Messages', 'Own inbox/sent threads only', ['student', 'red_team', 'admin'], 'public/messages.php'],
    ['Submit Report', 'Create draft/submitted reports', ['student', 'admin'], 'public/submit_report.php'],
    ['My Reports', 'Own reports and feedback', ['student', 'admin'], 'public/my_reports.php'],
    ['Daily Reflection', 'Own reflection for the current simulation day', ['student'], 'public/reflection.php'],
    ['Student Task Checklist', 'Own task progress', ['student'], 'public/student_tasks.php'],
    ['Reports Overview', 'Public accepted/finalized reports; admin/red team see review corpus', ['student', 'red_team', 'admin'], 'public/reports.php'],
    ['Red Team Queue', 'Filter, assign, score, and review reports', ['red_team', 'admin'], 'public/red_team_queue.php'],
    ['Detailed Review Reports', 'Bulk status updates and feedback links', ['red_team', 'admin'], 'public/review_reports.php'],
    ['Report Feedback / Rubric', 'Feedback, rubric scores, report versions', ['red_team', 'admin'], 'public/report_feedback.php'],
    ['Manage Map Incidents', 'Create, edit, delete, import map incidents', ['red_team', 'admin'], 'public/post_inject.php'],
    ['Media Library', 'Reusable uploaded media', ['red_team', 'admin'], 'public/media_library.php'],
    ['Sector Dashboard', 'Sector/team coordination metrics', ['red_team', 'admin'], 'public/sector_dashboard.php'],
    ['Presence', 'Participant online status and last activity', ['red_team', 'admin'], 'public/presence.php'],
    ['Debrief Dashboard', 'Story, metrics, feedback moments, print/PDF', ['red_team', 'admin'], 'public/debrief_dashboard.php'],
    ['Instructor Alerts', 'Operational alerts and alert resolution', ['red_team', 'admin'], 'public/instructor_alerts.php'],
    ['Setup Wizard', 'Exercise setup flow', ['admin'], 'public/setup_wizard.php'],
    ['Demo Scenario Seed', 'Add sample users, content, reports, chat, feedback, and reflection for rehearsal', ['admin'], 'public/demo_seed.php'],
    ['Control Center', 'Simulation day/state controls', ['admin'], 'public/simulation_control.php'],
    ['News Schedule', 'Create/import/export scheduled news', ['admin'], 'public/post_news.php'],
    ['Report Deadlines', 'Configure submission windows', ['admin'], 'public/report_deadlines.php'],
    ['Rubric Config', 'Edit rubric criteria and scoring weights', ['admin'], 'public/rubric_config.php'],
    ['Manage Positions', 'Add, rename, change sectors, retire, and restore simulation positions', ['admin'], 'public/manage_positions.php'],
    ['Manage Roles', 'Create/import/suspend users and assign roles', ['admin'], 'public/manage_roles.php'],
    ['Broadcast', 'Instructor announcements', ['admin'], 'public/broadcast.php'],
    ['Observer Notes', 'Private instructor notes on students/reports/injects/days', ['admin'], 'public/observer_notes.php'],
    ['Scenario Templates', 'Save/apply reusable exercise packages', ['admin'], 'public/scenario_templates.php'],
    ['Backup / Restore', 'Restore setup data from CSV/ZIP', ['admin'], 'public/backup_restore.php'],
    ['Debrief Export', 'CSV/ZIP exports of exercise data', ['admin'], 'public/debrief_export.php'],
    ['Gradebook', 'Student grading summary across reports, rubric, engagement, reflection, and notes', ['admin'], 'public/gradebook.php'],
    ['Archive Snapshots', 'Frozen JSON archive of the completed exercise record', ['admin'], 'public/archive_snapshots.php'],
    ['Reset Simulation', 'Clear selected live exercise data', ['admin'], 'public/reset_simulation.php'],
    ['Audit Log', 'Tamper-evident admin action log', ['admin'], 'public/audit_log.php'],
    ['System Health', 'Deployment and runtime readiness checks', ['admin'], 'public/system_health.php'],
    ['Permission Audit', 'This access matrix', ['admin'], 'public/permission_audit.php'],
];

$sensitiveAreas = array_values(array_filter($areas, static function ($area) {
    return count($area[2]) === 1 && in_array('admin', $area[2], true);
}));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Permission Audit</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Permission Audit</h1><p>Role access matrix for privacy-sensitive workflows</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="metric-strip">
      <article><span>Student Areas</span><strong><?= count(array_filter($areas, static fn($area) => in_array('student', $area[2], true))) ?></strong><small>available to students</small></article>
      <article><span>Red Team Areas</span><strong><?= count(array_filter($areas, static fn($area) => in_array('red_team', $area[2], true))) ?></strong><small>review and operations</small></article>
      <article><span>Admin-Only Areas</span><strong><?= count($sensitiveAreas) ?></strong><small>private or destructive controls</small></article>
    </section>

    <section class="card">
      <h2>Access Matrix</h2>
      <div class="responsive-table permission-table" role="table" aria-label="Permission access matrix">
        <span role="columnheader">Area</span>
        <span role="columnheader">Student</span>
        <span role="columnheader">Red Team</span>
        <span role="columnheader">Admin</span>
        <span role="columnheader">Notes</span>
        <?php foreach ($areas as $area): ?>
          <span role="cell"><a href="<?= htmlspecialchars(appUrl($area[3])) ?>"><?= htmlspecialchars($area[0]) ?></a></span>
          <?php foreach (array_keys($roles) as $role): ?>
            <span role="cell"><span class="status-badge <?= in_array($role, $area[2], true) ? 'status-accepted' : 'status-rejected' ?>"><?= in_array($role, $area[2], true) ? 'Allowed' : 'Blocked' ?></span></span>
          <?php endforeach; ?>
          <span role="cell"><?= htmlspecialchars($area[1]) ?></span>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="card">
      <h2>Privacy-Sensitive Admin Areas</h2>
      <div class="feed-list dashboard-scroll-feed">
        <?php foreach ($sensitiveAreas as $area): ?>
          <div class="feed-item">
            <strong><?= htmlspecialchars($area[0]) ?></strong>
            <p><?= htmlspecialchars($area[1]) ?></p>
            <a href="<?= htmlspecialchars(appUrl($area[3])) ?>">Open</a>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
