<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

$stmt = $pdo->query('SELECT COUNT(*) AS total_reports FROM reports');
$totalReports = $stmt->fetch();
$stmt = $pdo->query("SELECT COUNT(*) AS under_review_reports FROM reports WHERE status = 'under_review'");
$underReviewReports = $stmt->fetch();
$stmt = $pdo->query("SELECT COUNT(*) AS needs_revision_reports FROM reports WHERE status = 'needs_revision'");
$needsRevisionReports = $stmt->fetch();
$stmt = $pdo->query("SELECT COUNT(*) AS accepted_reports FROM reports WHERE status = 'accepted'");
$acceptedReports = $stmt->fetch();
$stmt = $pdo->query("SELECT COUNT(*) AS rejected_reports FROM reports WHERE status = 'rejected'");
$rejectedReports = $stmt->fetch();
$stmt = $pdo->query("SELECT COUNT(*) AS finalized_reports FROM reports WHERE status = 'finalized'");
$finalizedReports = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_users FROM users WHERE is_suspended = 0');
$totalUsers = $stmt->fetch();
$stmt = $pdo->query('SELECT COUNT(*) AS total_events FROM timeline_events');
$totalEvents = $stmt->fetch();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Incident Command</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Incident Command</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <div class="grid">
      <article class="card"><h3>Total Reports</h3><p><?= (int)$totalReports['total_reports'] ?></p></article>
      <article class="card"><h3>Under Review</h3><p><?= (int)$underReviewReports['under_review_reports'] ?></p></article>
      <article class="card"><h3>Needs Revision</h3><p><?= (int)$needsRevisionReports['needs_revision_reports'] ?></p></article>
      <article class="card"><h3>Accepted Reports</h3><p><?= (int)$acceptedReports['accepted_reports'] ?></p></article>
      <article class="card"><h3>Rejected Reports</h3><p><?= (int)$rejectedReports['rejected_reports'] ?></p></article>
      <article class="card"><h3>Finalized Reports</h3><p><?= (int)$finalizedReports['finalized_reports'] ?></p></article>
      <article class="card"><h3>Active Participants</h3><p><?= (int)$totalUsers['total_users'] ?></p></article>
      <article class="card"><h3>Timeline Events</h3><p><?= (int)$totalEvents['total_events'] ?></p></article>
      <article class="card"><h3>Operational Note</h3><p>Coordinate through reports, chat, and live injects to maintain a unified response posture.</p></article>
    </div>
  </main>
</body>
</html>
