<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin', 'red_team']);
$roleLabels = $auth->getRoles();

$users = $pdo->query('SELECT id, full_name, email, role, position, last_seen_at, is_suspended, suspension_reason FROM users ORDER BY is_suspended ASC, last_seen_at IS NULL ASC, last_seen_at DESC, full_name ASC')->fetchAll();
$roleCounts = $pdo->query("SELECT role, COUNT(*) AS total, SUM(CASE WHEN is_suspended = 0 AND last_seen_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) THEN 1 ELSE 0 END) AS online FROM users WHERE is_suspended = 0 GROUP BY role ORDER BY role ASC")->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Participant Presence</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div><h1>Participant Presence</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="metric-strip presence-metrics">
      <?php foreach ($roleCounts as $count): ?>
        <article>
          <span><?= htmlspecialchars($roleLabels[$count['role']] ?? $count['role']) ?></span>
          <strong><?= (int)$count['online'] ?></strong>
          <small><?= (int)$count['total'] ?> total</small>
        </article>
      <?php endforeach; ?>
    </section>
    <section class="card">
      <h2>Last Activity</h2>
      <div class="feed-list scroll-feed">
        <?php foreach ($users as $item): ?>
          <?php $sector = positionSectorLabel($pdo, (string)$item['position']); ?>
          <article class="feed-item">
            <strong><?= htmlspecialchars($item['full_name']) ?></strong>
            <p><?= htmlspecialchars($roleLabels[$item['role']] ?? $item['role']) ?> · <?= htmlspecialchars($sector) ?> · <?= htmlspecialchars($item['position']) ?><?= !empty($item['is_suspended']) ? ' · Suspended' : '' ?></p>
            <small><?= !empty($item['is_suspended']) ? htmlspecialchars($item['suspension_reason'] ?: 'Account suspended') : (!empty($item['last_seen_at']) ? 'Last seen ' . htmlspecialchars($item['last_seen_at']) : 'No activity recorded') ?></small>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
