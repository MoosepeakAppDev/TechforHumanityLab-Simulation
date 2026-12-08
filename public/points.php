<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$rules = pointRules();
$myTotals = [];
if (in_array($user['role'] ?? '', ['student', 'red_team'], true)) {
    $stmt = $pdo->prepare('SELECT event_type, COUNT(*) AS events, COALESCE(SUM(points), 0) AS points FROM point_events WHERE user_id = ? GROUP BY event_type');
    $stmt->execute([(int)$user['id']]);
    $myTotals = array_column($stmt->fetchAll(), null, 'event_type');
}
$myTotal = array_sum(array_map(static fn($row) => (int)$row['points'], $myTotals));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>How Points Work</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>How Points Work</h1><p>Engagement points: exactly what earns them</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="card">
      <h2>The rules</h2>
      <p>Engagement points recognise participation. They are separate from the rubric grade your instructor and the red team give your reports. Students and red team members earn points the same way.</p>
      <div class="table-scroll">
        <table class="points-table">
          <caption class="visually-hidden">Point rules</caption>
          <thead><tr><th scope="col">Activity</th><th scope="col">Points</th><th scope="col">When</th><th scope="col">Limit</th><?php if ($myTotals || in_array($user['role'] ?? '', ['student', 'red_team'], true)): ?><th scope="col">You so far</th><?php endif; ?></tr></thead>
          <tbody>
            <?php foreach ($rules as $type => $rule): ?>
              <?php if ((int)$rule['points'] === 0) { continue; } ?>
              <tr>
                <th scope="row"><?= htmlspecialchars($rule['label']) ?></th>
                <td><?= (int)$rule['points'] ?></td>
                <td><?= htmlspecialchars($rule['when']) ?></td>
                <td><?= htmlspecialchars($rule['limit']) ?></td>
                <?php if (in_array($user['role'] ?? '', ['student', 'red_team'], true)): ?><td><?= (int)($myTotals[$type]['points'] ?? 0) ?></td><?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if (in_array($user['role'] ?? '', ['student', 'red_team'], true)): ?><p><strong>Your total: <?= (int)$myTotal ?> points.</strong></p><?php endif; ?>
    </section>
    <section class="card">
      <h2>Getting credit for teamwork</h2>
      <ul>
        <li>Whoever types and submits a report is its author. Everyone the author tags as a collaborator (by role, or from the personnel directory) earns collaborator credit when the report is submitted.</li>
        <li>Worked something out face to face? The author can record it under “In-person coordination” on the report. Everyone listed, and the author, earns coordination credit, and reviewers can see it.</li>
        <li>Each credit counts once per report, however many times the report is edited.</li>
      </ul>
    </section>
  </main>
</body>
</html>
