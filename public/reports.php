<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$statusFilter = (string)($_GET['status'] ?? '');
$statusLabels = [
    'in_progress' => 'Reports In Progress',
    'finalized' => 'Finalized Reports',
];

$reportSql = 'SELECT reports.*, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name FROM reports LEFT JOIN users ON users.id = reports.user_id';
$conditions = [];
$params = [];
if (in_array($user['role'] ?? '', ['admin', 'red_team'], true)) {
    if ($statusFilter === 'in_progress') {
        $conditions[] = "reports.status IN ('submitted', 'under_review', 'needs_revision')";
    } elseif ($statusFilter === 'finalized') {
        $conditions[] = "reports.status = 'finalized'";
    }
} else {
    $conditions[] = "(reports.status IN ('accepted', 'finalized') OR reports.user_id = ? OR (reports.user_id IS NULL AND reports.submitted_by_name = ?))";
    $params[] = (int)$user['id'];
    $params[] = (string)$user['full_name'];
    if ($statusFilter === 'in_progress') {
        $conditions[] = "reports.status IN ('submitted', 'under_review', 'needs_revision')";
    } elseif ($statusFilter === 'finalized') {
        $conditions[] = "reports.status = 'finalized'";
    }
}
$sql = $reportSql . ($conditions ? ' WHERE ' . implode(' AND ', $conditions) : '') . ' ORDER BY reports.created_at DESC LIMIT 20';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$reports = $stmt->fetchAll();
$feedbackStmt = $pdo->prepare('SELECT * FROM report_feedback WHERE report_id = ? ORDER BY created_at DESC LIMIT 1');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Reports</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Reports</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <h2><?= htmlspecialchars($statusLabels[$statusFilter] ?? 'Simulation Reports') ?></h2>
    <p><a href="<?= htmlspecialchars(appUrl('public/submit_report.php')) ?>">Submit a new report</a></p>
    <p><a href="<?= htmlspecialchars(appUrl('public/my_reports.php')) ?>">Track my reports</a></p>
    <?php if ($user['role'] === 'admin' || $user['role'] === 'red_team'): ?><p><a href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Open red team queue</a></p><?php endif; ?>
    <?php if ($statusFilter !== ''): ?><p><a href="<?= htmlspecialchars(appUrl('public/reports.php')) ?>">View all reports</a></p><?php endif; ?>
    <?php if (!$reports): ?><p class="empty-state">No reports match this view.</p><?php endif; ?>
    <?php foreach ($reports as $report): ?>
      <article class="card" id="report-<?= (int)$report['id'] ?>">
        <h3><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$report['id'])) ?>"><?= htmlspecialchars($report['title']) ?></a></h3>
        <p><?= htmlspecialchars($report['body']) ?></p>
        <?php if (!empty($report['submitter_name'])): ?><small>Submitted by: <?= htmlspecialchars($report['submitter_name']) ?></small><br><?php endif; ?>
        <?php if (!empty($report['submitter_role']) || !empty($report['submitter_position']) || !empty($report['submitter_sector'])): ?>
          <small>
            Submitter context:
            <?= !empty($report['submitter_role']) ? htmlspecialchars($report['submitter_role']) : 'Role not logged' ?>
            <?= !empty($report['submitter_position']) ? ' · ' . htmlspecialchars($report['submitter_position']) : '' ?>
            <?= !empty($report['submitter_sector']) ? ' · ' . htmlspecialchars($report['submitter_sector']) : '' ?>
          </small><br>
        <?php endif; ?>
        <?php if (!empty($report['collaborated_roles'])): ?><small>Collaborated with: <?= htmlspecialchars($report['collaborated_roles']) ?></small><br><?php endif; ?>
        <?= reportEvidenceHtml($pdo, (int)$report['id']) ?>
        <small>Status: <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span> | Created: <?= htmlspecialchars($report['created_at']) ?></small>
        <?= reportLifecycleHtml((string)$report['status']) ?>
        <?php if (!empty($report['updated_at'])): ?><br><small>Updated: <?= htmlspecialchars($report['updated_at']) ?></small><?php endif; ?>
        <?php $isReportOwner = (int)($report['user_id'] ?? 0) === (int)$user['id'] || (string)($report['submitted_by_name'] ?? '') === (string)$user['full_name']; ?>
        <?php if ($isReportOwner && $report['status'] !== 'finalized'): ?><p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/edit_report.php?id=' . (int)$report['id'])) ?>">Edit Report</a></p><?php endif; ?>
        <?php $feedbackStmt->execute([(int)$report['id']]); $latestFeedback = $feedbackStmt->fetch(); ?>
        <?php if ($latestFeedback): ?>
          <div class="feedback-strip">
            <div>
              <strong>Latest feedback from <?= htmlspecialchars($latestFeedback['reviewer_name']) ?></strong>
              <p><?= htmlspecialchars($latestFeedback['feedback']) ?></p>
              <small><?= htmlspecialchars($latestFeedback['created_at']) ?></small>
            </div>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </main>
</body>
</html>
