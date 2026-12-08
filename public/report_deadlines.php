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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $dueDay = max(1, min(5, (int)($_POST['due_day'] ?? 1)));
        $dueTime = trim($_POST['due_time'] ?? '');
        $dueTime = $dueTime === '' ? null : $dueTime;
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        if ($title === '') {
            $message = 'Please provide a deadline title.';
            $messageClass = 'error';
        } elseif ($id > 0) {
            $stmt = $pdo->prepare('UPDATE submission_deadlines SET title = ?, due_day = ?, due_time = ?, is_active = ? WHERE id = ?');
            $stmt->execute([$title, $dueDay, $dueTime, $isActive, $id]);
            $message = 'Deadline updated.';
        } else {
            $stmt = $pdo->prepare('INSERT INTO submission_deadlines (title, due_day, due_time, is_active) VALUES (?, ?, ?, ?)');
            $stmt->execute([$title, $dueDay, $dueTime, $isActive]);
            $message = 'Deadline added.';
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM submission_deadlines WHERE id = ?');
        $stmt->execute([$id]);
        $message = 'Deadline deleted.';
    }
}

$stmt = $pdo->query('SELECT * FROM submission_deadlines ORDER BY due_day ASC, due_time ASC, title ASC');
$deadlines = $stmt->fetchAll();
$editId = (int)($_GET['edit'] ?? 0);
$editDeadline = null;
foreach ($deadlines as $deadline) {
    if ((int)$deadline['id'] === $editId) {
        $editDeadline = $deadline;
        break;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Report Deadlines</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Report Deadlines</h1>
      <p>Submission windows for the active simulation</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2><?= $editDeadline ? 'Edit Deadline' : 'Add Deadline' ?></h2>
        </div>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= (int)($editDeadline['id'] ?? 0) ?>">
          <label>Title</label>
          <input type="text" name="title" value="<?= htmlspecialchars($editDeadline['title'] ?? '') ?>" placeholder="Day 1 report due" required>
          <label>Due simulation day</label>
          <input type="number" name="due_day" min="1" max="5" value="<?= (int)($editDeadline['due_day'] ?? getCurrentSimulationDay($pdo)) ?>" required>
          <label>Due time</label>
          <input type="time" name="due_time" value="<?= !empty($editDeadline['due_time']) ? htmlspecialchars(substr((string)$editDeadline['due_time'], 0, 5)) : '' ?>">
          <label class="checkbox-row">
            <input type="checkbox" name="is_active" value="1" <?= !isset($editDeadline['is_active']) || (int)$editDeadline['is_active'] === 1 ? 'checked' : '' ?>>
            Active
          </label>
          <button type="submit"><?= $editDeadline ? 'Update Deadline' : 'Add Deadline' ?></button>
        </form>
      </article>

      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Current Deadlines</h2>
        </div>
        <div class="feed-list scroll-feed">
          <?php if (!$deadlines): ?><p class="empty-state">No deadlines are configured yet.</p><?php endif; ?>
          <?php foreach ($deadlines as $deadline): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars($deadline['title']) ?></strong>
              <small>Day <?= (int)$deadline['due_day'] ?><?= !empty($deadline['due_time']) ? ' · ' . htmlspecialchars(substr((string)$deadline['due_time'], 0, 5)) : '' ?> · <?= (int)$deadline['is_active'] === 1 ? 'Active' : 'Inactive' ?></small>
              <div class="inline-actions">
                <a href="<?= htmlspecialchars(appUrl('public/report_deadlines.php?edit=' . (int)$deadline['id'])) ?>">Edit</a>
                <form method="post" class="inline-form compact-inline-form" onsubmit="return confirm('Delete this deadline? Existing reports keep their stored deadline label.');">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$deadline['id'] ?>">
                  <button type="submit">Delete</button>
                </form>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
</body>
</html>
