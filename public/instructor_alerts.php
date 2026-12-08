<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin', 'red_team']);
$message = '';
$messageClass = 'success';

generateInstructorAlerts($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = (string)($_POST['action'] ?? '');
    $alertId = (int)($_POST['alert_id'] ?? 0);
    if ($action === 'resolve' && $alertId > 0) {
        $stmt = $pdo->prepare('UPDATE instructor_alerts SET is_resolved = 1, resolved_at = NOW() WHERE id = ?');
        $stmt->execute([$alertId]);
        logActivity($pdo, 'instructor_alert_resolved', 'Instructor alert resolved', 'Alert #' . $alertId, $user, 'public/instructor_alerts.php');
        $message = 'Alert resolved.';
    } elseif ($action === 'reopen' && $alertId > 0) {
        $stmt = $pdo->prepare('UPDATE instructor_alerts SET is_resolved = 0, resolved_at = NULL WHERE id = ?');
        $stmt->execute([$alertId]);
        $message = 'Alert reopened.';
    }
}

$filter = (string)($_GET['filter'] ?? 'open');
if ($filter === 'resolved') {
    $stmt = $pdo->query('SELECT * FROM instructor_alerts WHERE is_resolved = 1 ORDER BY resolved_at DESC, created_at DESC LIMIT 100');
} elseif ($filter === 'all') {
    $stmt = $pdo->query('SELECT * FROM instructor_alerts ORDER BY is_resolved ASC, created_at DESC LIMIT 150');
} else {
    $stmt = $pdo->query('SELECT * FROM instructor_alerts WHERE is_resolved = 0 ORDER BY CASE severity WHEN "critical" THEN 1 WHEN "warning" THEN 2 ELSE 3 END, created_at DESC LIMIT 100');
}
$alerts = $stmt->fetchAll();
$openCount = (int)$pdo->query('SELECT COUNT(*) FROM instructor_alerts WHERE is_resolved = 0')->fetchColumn();
$criticalCount = (int)$pdo->query("SELECT COUNT(*) FROM instructor_alerts WHERE is_resolved = 0 AND severity = 'critical'")->fetchColumn();
$warningCount = (int)$pdo->query("SELECT COUNT(*) FROM instructor_alerts WHERE is_resolved = 0 AND severity = 'warning'")->fetchColumn();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Instructor Alerts</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Instructor Alerts</h1><p>Automatic alerts for exercise operations</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="metric-strip">
      <article><span>Open Alerts</span><strong><?= (int)$openCount ?></strong><small>unresolved</small></article>
      <article><span>Critical</span><strong><?= (int)$criticalCount ?></strong><small>suspension and urgent issues</small></article>
      <article><span>Warnings</span><strong><?= (int)$warningCount ?></strong><small>deadlines, inactivity, inject response</small></article>
    </section>
    <section class="card">
      <div class="panel-heading">
        <h2>Alert Queue</h2>
        <div class="inline-actions">
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/instructor_alerts.php')) ?>">Open</a>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/instructor_alerts.php?filter=resolved')) ?>">Resolved</a>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/instructor_alerts.php?filter=all')) ?>">All</a>
        </div>
      </div>
      <div class="feed-list dashboard-scroll-feed">
        <?php if (!$alerts): ?><p class="empty-state">No alerts match this view.</p><?php endif; ?>
        <?php foreach ($alerts as $alert): ?>
          <article class="feed-item alert-item alert-<?= htmlspecialchars($alert['severity']) ?>">
            <div class="panel-heading">
              <strong><?= htmlspecialchars($alert['title']) ?></strong>
              <span class="status-badge status-<?= $alert['severity'] === 'critical' ? 'rejected' : ($alert['severity'] === 'warning' ? 'needs_revision' : 'submitted') ?>"><?= htmlspecialchars(ucfirst($alert['severity'])) ?></span>
            </div>
            <?php if (!empty($alert['body'])): ?><p><?= htmlspecialchars($alert['body']) ?></p><?php endif; ?>
            <small><?= htmlspecialchars($alert['alert_type']) ?> · <?= htmlspecialchars($alert['created_at']) ?><?= !empty($alert['resolved_at']) ? ' · resolved ' . htmlspecialchars($alert['resolved_at']) : '' ?></small>
            <div class="inline-actions">
              <?php if (!empty($alert['related_url'])): ?><a class="button-link" href="<?= htmlspecialchars(appUrl($alert['related_url'])) ?>">Open Related Page</a><?php endif; ?>
              <form method="post" class="inline-form compact-inline-form">
                <?= csrfField() ?>
                <input type="hidden" name="alert_id" value="<?= (int)$alert['id'] ?>">
                <input type="hidden" name="action" value="<?= (int)$alert['is_resolved'] === 1 ? 'reopen' : 'resolve' ?>">
                <button type="submit"><?= (int)$alert['is_resolved'] === 1 ? 'Reopen' : 'Resolve' ?></button>
              </form>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
