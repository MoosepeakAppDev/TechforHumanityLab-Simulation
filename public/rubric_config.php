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
    $action = $_POST['action'] ?? 'save';
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE rubric_criteria SET is_active = 0 WHERE id = ?');
        $stmt->execute([$id]);
        logActivity($pdo, 'rubric_config_changed', 'Rubric criterion deactivated', 'Criterion #' . $id, $user, 'public/rubric_config.php');
        $message = 'Rubric criterion deactivated.';
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $label = trim($_POST['label'] ?? '');
        $weight = max(0, (float)($_POST['weight'] ?? 1));
        $maxScore = max(1, min(100, (int)($_POST['max_score'] ?? 5)));
        $displayOrder = (int)($_POST['display_order'] ?? 0);
        $isActive = !empty($_POST['is_active']) ? 1 : 0;
        if ($label === '') {
            $message = 'Please provide a criterion label.';
            $messageClass = 'error';
        } elseif ($id > 0) {
            $stmt = $pdo->prepare('UPDATE rubric_criteria SET label = ?, weight = ?, max_score = ?, display_order = ?, is_active = ? WHERE id = ?');
            $stmt->execute([$label, $weight, $maxScore, $displayOrder, $isActive, $id]);
            logActivity($pdo, 'rubric_config_changed', 'Rubric criterion updated: ' . $label, null, $user, 'public/rubric_config.php');
            $message = 'Rubric criterion updated.';
        } else {
            $stmt = $pdo->prepare('INSERT INTO rubric_criteria (label, weight, max_score, display_order, is_active) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$label, $weight, $maxScore, $displayOrder, $isActive]);
            logActivity($pdo, 'rubric_config_changed', 'Rubric criterion added: ' . $label, null, $user, 'public/rubric_config.php');
            $message = 'Rubric criterion added.';
        }
    }
}

$criteria = $pdo->query('SELECT * FROM rubric_criteria ORDER BY display_order ASC, id ASC')->fetchAll();
$editId = (int)($_GET['edit'] ?? 0);
$edit = null;
foreach ($criteria as $criterion) {
    if ((int)$criterion['id'] === $editId) {
        $edit = $criterion;
        break;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Rubric Configuration</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div><h1>Rubric Configuration</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <h2><?= $edit ? 'Edit Criterion' : 'Add Criterion' ?></h2>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
          <label>Label</label>
          <input type="text" name="label" value="<?= htmlspecialchars($edit['label'] ?? '') ?>" required>
          <label>Weight</label>
          <input type="number" name="weight" min="0" step="0.1" value="<?= htmlspecialchars((string)($edit['weight'] ?? '1')) ?>">
          <label>Max score</label>
          <input type="number" name="max_score" min="1" max="100" value="<?= (int)($edit['max_score'] ?? 5) ?>">
          <label>Display order</label>
          <input type="number" name="display_order" value="<?= (int)($edit['display_order'] ?? 0) ?>">
          <label class="checkbox-row"><input type="checkbox" name="is_active" value="1" <?= !isset($edit['is_active']) || (int)$edit['is_active'] === 1 ? 'checked' : '' ?>> Active</label>
          <button type="submit">Save Criterion</button>
        </form>
      </article>
      <article class="dashboard-panel panel-wide">
        <h2>Criteria</h2>
        <div class="feed-list">
          <?php foreach ($criteria as $criterion): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars($criterion['label']) ?></strong>
              <p>Weight <?= htmlspecialchars((string)$criterion['weight']) ?> · max <?= (int)$criterion['max_score'] ?> · order <?= (int)$criterion['display_order'] ?> · <?= (int)$criterion['is_active'] === 1 ? 'Active' : 'Inactive' ?></p>
              <div class="inline-actions">
                <a href="<?= htmlspecialchars(appUrl('public/rubric_config.php?edit=' . (int)$criterion['id'])) ?>">Edit</a>
                <form method="post" class="inline-form compact-inline-form">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$criterion['id'] ?>">
                  <button type="submit">Deactivate</button>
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
