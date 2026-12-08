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
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    if ($title !== '' && $description !== '') {
        addTimelineEvent($pdo, $title, $description);
        logActivity($pdo, 'timeline_event', 'Timeline event added: ' . $title, $description, $user, 'public/timeline.php');
        notifyAllUsers($pdo, 'New timeline event', $title, 'public/timeline.php', $user['id']);
        $message = 'Timeline event added.';
    } else {
        $message = 'Please provide both a title and description.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Post Timeline Event</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Post Timeline Event</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="success"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <form method="post" class="card">
      <?= csrfField() ?>
      <label>Title</label>
      <input type="text" name="title" required>
      <label>Description</label>
      <textarea name="description" rows="6" required></textarea>
      <button type="submit">Add Event</button>
    </form>
  </main>
</body>
</html>
