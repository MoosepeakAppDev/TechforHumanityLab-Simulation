<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Simulation Positions</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Simulation Positions</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <h2>Available Simulation Roles</h2>
    <div class="grid">
      <?php foreach (simulationPositions($pdo) as $position): ?>
        <article class="card"><?= htmlspecialchars($position) ?></article>
      <?php endforeach; ?>
    </div>
  </main>
</body>
</html>
