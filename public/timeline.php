<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

$stmt = $pdo->query('SELECT * FROM timeline_events ORDER BY created_at DESC');
$events = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Incident Timeline</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Incident Timeline</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <h2>Scenario Timeline</h2>
    <?php foreach ($events as $event): ?>
      <article class="card">
        <h3><?= htmlspecialchars($event['title']) ?></h3>
        <p><?= htmlspecialchars($event['description']) ?></p>
        <small><?= htmlspecialchars($event['created_at']) ?></small>
      </article>
    <?php endforeach; ?>
  </main>
</body>
</html>
