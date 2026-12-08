<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);
$reflectionId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare('SELECT sr.*, u.full_name, u.email, u.position, u.role FROM student_reflections sr LEFT JOIN users u ON u.id = sr.user_id WHERE sr.id = ? LIMIT 1');
$stmt->execute([$reflectionId]);
$reflection = $stmt->fetch();
$historyStmt = $pdo->prepare('SELECT id, reflection_day, created_at FROM student_reflections WHERE user_id = ? ORDER BY reflection_day ASC, created_at ASC');
$historyStmt->execute([(int)($reflection['user_id'] ?? 0)]);
$reflectionHistory = $historyStmt->fetchAll();
$studentName = $reflection ? (string)($reflection['full_name'] ?: $reflection['student_name']) : 'Reflection';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Student Reflection</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1><?= htmlspecialchars($studentName) ?></h1><p>Student reflection review</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if (!$reflection): ?>
      <article class="card">
        <h2>Reflection Not Found</h2>
        <p>This reflection could not be found.</p>
        <p><a href="<?= htmlspecialchars(appUrl('public/gradebook.php')) ?>">Return to gradebook</a></p>
      </article>
    <?php else: ?>
      <nav class="inline-actions" aria-label="Student reflections">
        <?php foreach ($reflectionHistory as $entry): ?>
          <a href="<?= htmlspecialchars(appUrl('public/reflection_view.php?id=' . (int)$entry['id'])) ?>"><?= $entry['reflection_day'] !== null ? 'Day ' . (int)$entry['reflection_day'] : 'Previous reflection' ?></a>
        <?php endforeach; ?>
      </nav>
      <section class="dashboard-panel">
        <div class="panel-heading">
          <h2>Reflection Details</h2>
          <a href="<?= htmlspecialchars(appUrl('public/gradebook.php')) ?>">Gradebook</a>
        </div>
        <div class="metric-strip">
          <article class="metric-card"><span>Student</span><strong><?= htmlspecialchars($studentName) ?></strong><small><?= htmlspecialchars($reflection['email'] ?? 'No email') ?></small></article>
          <article class="metric-card"><span>Role</span><strong><?= htmlspecialchars($reflection['position'] ?? 'Participant') ?></strong><small><?= ($reflection['role'] ?? '') === 'red_team' ? 'Red team member' : htmlspecialchars(positionSectorLabel($pdo, (string)($reflection['position'] ?? ''))) ?></small></article>
          <article class="metric-card"><span>Submitted</span><strong><?= htmlspecialchars($reflection['created_at']) ?></strong><small><?= !empty($reflection['updated_at']) ? 'Updated ' . htmlspecialchars($reflection['updated_at']) : 'Original submission' ?></small></article>
        </div>
      </section>

      <?php if ($reflection['reflection_day'] !== null): ?>
        <section class="dashboard-panel">
          <h2>Day <?= (int)$reflection['reflection_day'] ?> Reflection</h2>
          <p><?= htmlspecialchars(dailyReflectionPrompt()) ?></p>
          <p><?= nl2br(htmlspecialchars($reflection['noticed'])) ?></p>
        </section>
      <?php else: ?>
      <section class="dashboard-grid">
        <article class="dashboard-panel panel-wide">
          <h2>What did you notice during the exercise?</h2>
          <p><?= nl2br(htmlspecialchars($reflection['noticed'])) ?></p>
        </article>
        <article class="dashboard-panel panel-wide">
          <h2>What information, news, reports, or injects shaped your decisions?</h2>
          <p><?= nl2br(htmlspecialchars($reflection['information_used'])) ?></p>
        </article>
        <article class="dashboard-panel panel-wide">
          <h2>What would you do differently next time?</h2>
          <p><?= nl2br(htmlspecialchars($reflection['would_do_differently'])) ?></p>
        </article>
        <article class="dashboard-panel panel-wide">
          <h2>Self-assessment or closing comment</h2>
          <p><?= !empty($reflection['self_assessment']) ? nl2br(htmlspecialchars($reflection['self_assessment'])) : 'No self-assessment was provided.' ?></p>
        </article>
      </section>
      <?php endif; ?>
    <?php endif; ?>
  </main>
</body>
</html>
