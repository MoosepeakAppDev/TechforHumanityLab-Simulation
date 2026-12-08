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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_registration_setting') {
    verifyCsrfToken();
    setSimulationSetting($pdo, 'public_registration_enabled', !empty($_POST['public_registration_enabled']) ? '1' : '0');
    logActivity($pdo, 'public_registration_setting_changed', 'Public registration setting updated', !empty($_POST['public_registration_enabled']) ? 'Public self-registration enabled.' : 'Public self-registration disabled.', $user, 'public/admin.php');
    $message = 'Registration setting updated.';
}

$currentState = getSimulationState($pdo);
$currentDay = getCurrentSimulationDay($pdo);
$publicRegistrationEnabled = publicRegistrationEnabled($pdo);

$stmt = $pdo->query('SELECT COUNT(*) AS total_users FROM users WHERE is_suspended = 0');
$totalUsers = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_reports FROM reports');
$totalReports = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_messages FROM chat_messages');
$totalMessages = $stmt->fetch();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin Console</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Admin Console</h1>
      <p><?= htmlspecialchars(simulationStateLabel($currentState)) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="card">
      <h2>Landing Page Account Creation</h2>
      <p class="form-note">Control whether visitors can create their own student accounts from the landing page.</p>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_registration_setting">
        <label class="checkbox-row">
          <input type="checkbox" name="public_registration_enabled" value="1" <?= $publicRegistrationEnabled ? 'checked' : '' ?>>
          <span>Allow Create New Account on the landing page</span>
        </label>
        <button type="submit">Save Registration Setting</button>
      </form>
    </section>
    <div class="grid">
      <article class="card"><h3>Simulation State</h3><p><?= htmlspecialchars(simulationStateLabel($currentState)) ?></p></article>
      <article class="card"><h3>Users</h3><p><?= (int)$totalUsers['total_users'] ?></p></article>
      <article class="card"><h3>Reports</h3><p><?= (int)$totalReports['total_reports'] ?></p></article>
      <article class="card"><h3>Messages</h3><p><?= (int)$totalMessages['total_messages'] ?></p></article>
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
      <article class="card"><h3>Engagement Controls</h3><p><a href="<?= htmlspecialchars(appUrl('public/admin_dashboard.php')) ?>">Manage student visibility</a></p></article>
      <article class="card"><h3>Teacher Broadcast</h3><p><a href="<?= htmlspecialchars(appUrl('public/broadcast.php')) ?>">Send announcement</a></p></article>
      <article class="card"><h3>Report Deadlines</h3><p><a href="<?= htmlspecialchars(appUrl('public/report_deadlines.php')) ?>">Manage submission windows</a></p></article>
      <article class="card"><h3>Reset Simulation</h3><p><a href="<?= htmlspecialchars(appUrl('public/reset_simulation.php')) ?>">Clear live exercise data</a></p></article>
    </div>
  </main>
</body>
</html>
