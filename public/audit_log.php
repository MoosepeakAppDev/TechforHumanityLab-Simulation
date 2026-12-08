<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

$rows = $pdo->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 300')->fetchAll();
$previous = null;
$verified = true;
foreach (array_reverse($rows) as $row) {
    if ($previous !== null && $row['previous_hash'] !== $previous) {
        $verified = false;
        break;
    }
    $previous = $row['entry_hash'];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Audit Log</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div>
      <h1>Audit Log</h1>
      <p><?= $verified ? 'Hash chain verified for visible records' : 'Hash chain warning detected' ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="card">
      <h2>Important Actions</h2>
      <div class="feed-list scroll-feed">
        <?php if (!$rows): ?><p class="empty-state">No audit events yet.</p><?php endif; ?>
        <?php foreach ($rows as $row): ?>
          <article class="feed-item">
            <strong>#<?= (int)$row['id'] ?> · <?= htmlspecialchars($row['title']) ?></strong>
            <?php if (!empty($row['body'])): ?><p><?= htmlspecialchars($row['body']) ?></p><?php endif; ?>
            <small><?= htmlspecialchars($row['event_type']) ?> · <?= htmlspecialchars($row['actor_name'] ?? 'System') ?> · <?= htmlspecialchars($row['created_at']) ?></small>
            <small>hash <?= htmlspecialchars(substr($row['entry_hash'], 0, 16)) ?> · previous <?= htmlspecialchars(substr((string)$row['previous_hash'], 0, 16)) ?></small>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
