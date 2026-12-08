<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);
$submissions = $pdo->query('SELECT * FROM contact_submissions ORDER BY created_at DESC LIMIT 200')->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Contact Submissions</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Contact Submissions</h1><p>Landing page contact requests</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="dashboard-panel">
      <div class="panel-heading">
        <h2>Recent Messages</h2>
      </div>
      <div class="feed-list dashboard-scroll-feed">
        <?php if (!$submissions): ?><p class="empty-state">No contact submissions yet.</p><?php endif; ?>
        <?php foreach ($submissions as $submission): ?>
          <article class="feed-item">
            <strong><?= htmlspecialchars($submission['full_name']) ?></strong>
            <small>
              <?= htmlspecialchars($submission['email']) ?>
              <?= !empty($submission['organization']) ? ' · ' . htmlspecialchars($submission['organization']) : '' ?>
              · <?= htmlspecialchars($submission['created_at']) ?>
            </small>
            <p><?= nl2br(htmlspecialchars($submission['message'])) ?></p>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
