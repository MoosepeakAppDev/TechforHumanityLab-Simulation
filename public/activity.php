<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

$activityTotal = (int)$pdo->query('SELECT COUNT(*) FROM activity_events')->fetchColumn();
[$activityPage, $activityPageCount, $activityOffset] = paginate($activityTotal, 30, $_GET['page'] ?? 1);
$stmt = $pdo->query('SELECT * FROM activity_events ORDER BY created_at DESC, id DESC LIMIT 30 OFFSET ' . (int)$activityOffset);
$events = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Activity Feed</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Activity Feed</h1>
      <p>Recent activity across the live simulation</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container activity-page">
    <section class="card activity-card">
      <div class="feed-list activity-feed activity-scroll-feed">
        <?php if (!$events): ?><p class="empty-state">No activity has been recorded yet.</p><?php endif; ?>
        <?php foreach ($events as $event): ?>
          <article class="feed-item activity-item activity-<?= htmlspecialchars($event['event_type']) ?>">
            <strong><?= htmlspecialchars($event['title']) ?></strong>
            <?php if (!empty($event['body'])): ?><p><?= htmlspecialchars($event['body']) ?></p><?php endif; ?>
            <small>
              <?= htmlspecialchars($event['created_at']) ?>
              <?= $event['actor_name'] ? ' · ' . htmlspecialchars($event['actor_name']) : '' ?>
              <?= $event['actor_role'] ? ' · ' . htmlspecialchars($event['actor_role']) : '' ?>
            </small>
            <?php $relatedUrl = safeRelatedUrl($event['related_url'] ?? null); ?>
            <?php if ($relatedUrl): ?>
              <a href="<?= htmlspecialchars(appUrl($relatedUrl)) ?>">Open related page</a>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?= pagerHtml('public/activity.php', $activityPage, $activityPageCount, 'Activity pages') ?>
  </main>
</body>
</html>
