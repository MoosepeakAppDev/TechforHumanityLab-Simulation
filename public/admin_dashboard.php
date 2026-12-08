<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);
$message = '';
$messageClass = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'engagement_visibility') {
        setSimulationSetting($pdo, 'student_engagement_dashboard_enabled', !empty($_POST['student_engagement_dashboard_enabled']) ? '1' : '0');
        setSimulationSetting($pdo, 'student_engagement_rank_enabled', !empty($_POST['student_engagement_rank_enabled']) ? '1' : '0');
        $message = 'Student engagement visibility updated.';
    }
}

$currentState = getSimulationState($pdo);
$currentDay = getCurrentSimulationDay($pdo);
$studentEngagementEnabled = studentEngagementDashboardEnabled($pdo);
$studentRankEnabled = studentEngagementRankEnabled($pdo);

$stmt = $pdo->query('SELECT COUNT(*) AS total_users FROM users WHERE is_suspended = 0');
$totalUsers = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_reports FROM reports');
$totalReports = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_news FROM news_items');
$totalNews = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_injects FROM map_injects');
$totalInjects = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_events FROM timeline_events');
$totalEvents = $stmt->fetch();
$stmt = $pdo->query('SELECT COALESCE(SUM(points), 0) AS total_points FROM point_events');
$totalPoints = $stmt->fetch();
$stmt = $pdo->query('SELECT COALESCE(SUM(points), 0) AS today_points FROM point_events WHERE DATE(created_at) = CURDATE()');
$todayPoints = $stmt->fetch();
$stmt = $pdo->query("SELECT users.id, users.full_name, users.role, users.position, COALESCE(SUM(point_events.points), 0) AS total_points FROM users LEFT JOIN point_events ON point_events.user_id = users.id WHERE users.role IN ('student', 'red_team') AND users.is_suspended = 0 GROUP BY users.id, users.full_name, users.role, users.position ORDER BY total_points DESC, users.full_name ASC LIMIT 10");
$engagementLeaders = $stmt->fetchAll();
$maxEngagementPoints = 0;
foreach ($engagementLeaders as $leader) {
    $maxEngagementPoints = max($maxEngagementPoints, (int)$leader['total_points']);
}
$stmt = $pdo->query("SELECT event_type, COALESCE(SUM(points), 0) AS total_points, COUNT(*) AS event_count FROM point_events GROUP BY event_type ORDER BY total_points DESC, event_type ASC");
$pointBreakdown = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin Dashboard</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Admin Dashboard</h1>
      <p><?= htmlspecialchars(simulationStateLabel($currentState)) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <div class="grid">
      <article class="card"><h3>Simulation State</h3><p><?= htmlspecialchars(simulationStateLabel($currentState)) ?></p></article>
      <article class="card"><h3>Users</h3><p><?= (int)$totalUsers['total_users'] ?></p></article>
      <article class="card"><h3>Reports</h3><p><?= (int)$totalReports['total_reports'] ?></p></article>
      <article class="card"><h3>News Items</h3><p><?= (int)$totalNews['total_news'] ?></p></article>
      <article class="card"><h3>Map Injects</h3><p><?= (int)$totalInjects['total_injects'] ?></p></article>
      <article class="card"><h3>Timeline Events</h3><p><?= (int)$totalEvents['total_events'] ?></p></article>
      <article class="card"><h3>Engagement Points</h3><p><?= (int)$totalPoints['total_points'] ?></p><small><?= (int)$todayPoints['today_points'] ?> earned today</small></article>
      <article class="card"><h3>Setup Wizard</h3><p><a href="<?= htmlspecialchars(appUrl('public/setup_wizard.php')) ?>">Prepare a new exercise</a></p></article>
      <article class="card"><h3>Preflight Checklist</h3><p><a href="<?= htmlspecialchars(appUrl('public/preflight_checklist.php')) ?>">Run end-to-end rehearsal</a></p></article>
      <article class="card"><h3>Deployment Validation</h3><p><a href="<?= htmlspecialchars(appUrl('public/deployment_validation.php')) ?>">Check server readiness</a></p></article>
      <article class="card"><h3>Instructor Runbook</h3><p><a href="<?= htmlspecialchars(appUrl('public/instructor_runbook.php')) ?>">Open live teaching guide</a></p></article>
      <article class="card"><h3>Student Quick Start</h3><p><a href="<?= htmlspecialchars(appUrl('public/student_quickstart.php')) ?>">Preview student guide</a></p></article>
      <article class="card"><h3>Debrief Export</h3><p><a href="<?= htmlspecialchars(appUrl('public/debrief_export.php')) ?>">Download exercise records</a></p></article>
      <article class="card"><h3>Backup / Restore</h3><p><a href="<?= htmlspecialchars(appUrl('public/backup_restore.php')) ?>">Protect or restore setup</a></p></article>
      <article class="card"><h3>Scenario Templates</h3><p><a href="<?= htmlspecialchars(appUrl('public/scenario_templates.php')) ?>">Save reusable exercises</a></p></article>
      <article class="card"><h3>Observer Notes</h3><p><a href="<?= htmlspecialchars(appUrl('public/observer_notes.php')) ?>">Private instructor notes</a></p></article>
      <article class="card"><h3>Sector Dashboard</h3><p><a href="<?= htmlspecialchars(appUrl('public/sector_dashboard.php')) ?>">View team coordination</a></p></article>
      <article class="card"><h3>Manage Positions</h3><p><a href="<?= htmlspecialchars(appUrl('public/manage_positions.php')) ?>">Add, edit, or retire positions</a></p></article>
      <article class="card"><h3>Role / Sector Calibration</h3><p><a href="<?= htmlspecialchars(appUrl('public/role_sector_calibration.php')) ?>">Tune sector mappings</a></p></article>
      <article class="card"><h3>Participant Presence</h3><p><a href="<?= htmlspecialchars(appUrl('public/presence.php')) ?>">See who is online</a></p></article>
      <article class="card"><h3>Media Library</h3><p><a href="<?= htmlspecialchars(appUrl('public/media_library.php')) ?>">Manage reusable media</a></p></article>
      <article class="card"><h3>Rubric Config</h3><p><a href="<?= htmlspecialchars(appUrl('public/rubric_config.php')) ?>">Edit scoring criteria</a></p></article>
      <article class="card"><h3>Debrief Dashboard</h3><p><a href="<?= htmlspecialchars(appUrl('public/debrief_dashboard.php')) ?>">View visual summary</a></p></article>
      <article class="card"><h3>Audit Log</h3><p><a href="<?= htmlspecialchars(appUrl('public/audit_log.php')) ?>">Review important actions</a></p></article>
      <article class="card"><h3>Engagement Summary</h3><p><a href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=engagement_summary')) ?>">Download CSV</a></p></article>
      <article class="card"><h3>Teacher Broadcast</h3><p><a href="<?= htmlspecialchars(appUrl('public/broadcast.php')) ?>">Send announcement</a></p></article>
      <article class="card"><h3>Report Deadlines</h3><p><a href="<?= htmlspecialchars(appUrl('public/report_deadlines.php')) ?>">Manage submission windows</a></p></article>
      <article class="card"><h3>Reset Simulation</h3><p><a href="<?= htmlspecialchars(appUrl('public/reset_simulation.php')) ?>">Clear live exercise data</a></p></article>
    </div>
    <section class="dashboard-grid">
      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Student Engagement Visibility</h2>
        </div>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="engagement_visibility">
          <label class="checkbox-row">
            <input type="checkbox" name="student_engagement_dashboard_enabled" value="1" <?= $studentEngagementEnabled ? 'checked' : '' ?>>
            Show students their engagement dashboard
          </label>
          <label class="checkbox-row">
            <input type="checkbox" name="student_engagement_rank_enabled" value="1" <?= $studentRankEnabled ? 'checked' : '' ?>>
            Show class rank to students
          </label>
          <button type="submit">Save Visibility Settings</button>
        </form>
      </article>
      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Student / Red Team Engagement</h2>
        </div>
        <div class="engagement-list">
          <?php if (!$engagementLeaders): ?><p class="empty-state">No engagement points have been recorded yet.</p><?php endif; ?>
          <?php foreach ($engagementLeaders as $leader): ?>
            <?php $percentage = $maxEngagementPoints > 0 ? max(4, ((int)$leader['total_points'] / $maxEngagementPoints) * 100) : 0; ?>
            <div class="engagement-row">
              <div>
                <strong><?= htmlspecialchars($leader['full_name']) ?></strong>
                <small><?= htmlspecialchars($auth->getRoles()[$leader['role']] ?? $leader['role']) ?> · <?= htmlspecialchars($leader['position']) ?></small>
              </div>
              <div class="engagement-meter" aria-label="<?= (int)$leader['total_points'] ?> points">
                <span style="width: <?= htmlspecialchars((string)$percentage) ?>%"></span>
              </div>
              <strong><?= (int)$leader['total_points'] ?></strong>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2>Point Sources</h2>
        </div>
        <div class="feed-list">
          <?php if (!$pointBreakdown): ?><p class="empty-state">No point activity yet.</p><?php endif; ?>
          <?php foreach ($pointBreakdown as $item): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars(pointEventLabel($item['event_type'])) ?></strong>
              <p><?= (int)$item['total_points'] ?> point<?= (int)$item['total_points'] === 1 ? '' : 's' ?></p>
              <small><?= (int)$item['event_count'] ?> event<?= (int)$item['event_count'] === 1 ? '' : 's' ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
</body>
</html>
