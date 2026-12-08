<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

if (in_array($user['role'] ?? '', ['admin', 'red_team'], true)) {
    $stmt = $pdo->query('SELECT * FROM chat_messages ORDER BY created_at DESC LIMIT 20');
    $messages = $stmt->fetchAll();
} else {
    $stmt = $pdo->prepare('SELECT * FROM chat_messages WHERE channel IN (?, ?) ORDER BY created_at DESC LIMIT 20');
    $stmt->execute(['all', userSectorChannel($pdo, $user)]);
    $messages = $stmt->fetchAll();
}
$stmt = $pdo->query('SELECT * FROM timeline_events ORDER BY created_at DESC LIMIT 5');
$events = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Live Collaboration</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
  <style>
    .auto-refresh { font-size: 0.9rem; color: #93c5fd; }
  </style>
</head>
<body>
  <header class="topbar">
    <div><h1>Live Collaboration</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <p class="auto-refresh">This view refreshes automatically when the page is reloaded.</p>
    <div class="grid">
      <section class="card">
        <h3>Recent Messages</h3>
        <?php foreach (array_reverse($messages) as $message): ?>
          <div class="card" style="background:#374151;">
            <strong><?= htmlspecialchars($message['sender_name']) ?></strong>
            <p><?= htmlspecialchars($message['message']) ?></p>
            <small><?= htmlspecialchars(CHAT_CHANNELS[$message['channel']] ?? $message['channel']) ?> · <?= htmlspecialchars($message['created_at']) ?></small>
          </div>
        <?php endforeach; ?>
      </section>
      <section class="card">
        <h3>Latest Scenario Updates</h3>
        <?php foreach ($events as $event): ?>
          <div class="card" style="background:#374151;">
            <strong><?= htmlspecialchars($event['title']) ?></strong>
            <p><?= htmlspecialchars($event['description']) ?></p>
          </div>
        <?php endforeach; ?>
      </section>
    </div>
  </main>
</body>
</html>
