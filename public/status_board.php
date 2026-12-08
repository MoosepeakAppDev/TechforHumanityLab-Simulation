<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$currentState = getSimulationState($pdo);
$currentDay = getCurrentSimulationDay($pdo);

$stmt = $pdo->query('SELECT COUNT(*) AS total_reports FROM reports');
$totalReports = $stmt->fetch();
$stmt = $pdo->query("SELECT COUNT(*) AS pending_reports FROM reports WHERE status IN ('submitted', 'under_review', 'needs_revision')");
$pendingReports = $stmt->fetch();
$stmt = $pdo->query("SELECT COUNT(*) AS finalized_reports FROM reports WHERE status = 'finalized'");
$finalizedReports = $stmt->fetch();
$stmt = $pdo->prepare('SELECT COUNT(*) AS total_messages FROM private_messages WHERE sender_id = ? OR recipient_id = ?');
$stmt->execute([(int)$user['id'], (int)$user['id']]);
$totalMessages = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_injects FROM map_injects');
$totalInjects = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_events FROM timeline_events');
$totalEvents = $stmt->fetch();
$statusMetrics = [
    ['Reports', (int)$totalReports['total_reports'], appUrl('public/reports.php')],
    ['Reports In Progress', (int)$pendingReports['pending_reports'], appUrl('public/reports.php?status=in_progress')],
    ['Finalized Reports', (int)$finalizedReports['finalized_reports'], appUrl('public/reports.php?status=finalized')],
    ['Messages', (int)$totalMessages['total_messages'], appUrl('public/messages.php')],
    ['Map Incidents', (int)$totalInjects['total_injects'], appUrl('public/map_live.php')],
    ['Timeline Events', (int)$totalEvents['total_events'], appUrl('public/timeline.php')],
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Status Board</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Status Board</h1>
      <p><?= htmlspecialchars(simulationStateLabel($currentState)) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <div class="grid">
      <article class="card"><h3>Simulation State</h3><p><?= htmlspecialchars(simulationStateLabel($currentState)) ?></p></article>
      <?php foreach ($statusMetrics as $metric): ?>
        <article class="card status-metric-card">
          <a href="<?= htmlspecialchars($metric[2]) ?>">
            <h3><?= htmlspecialchars($metric[0]) ?></h3>
            <p><?= (int)$metric[1] ?></p>
          </a>
        </article>
      <?php endforeach; ?>
    </div>
  </main>
</body>
</html>
