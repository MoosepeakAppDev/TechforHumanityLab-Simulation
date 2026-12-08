<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$reportId = (int)($_GET['id'] ?? 0);

$reportSql = 'SELECT reports.*, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name FROM reports LEFT JOIN users ON users.id = reports.user_id WHERE reports.id = ?';
$params = [$reportId];
if (!in_array($user['role'] ?? '', ['admin', 'red_team'], true)) {
    $reportSql .= " AND (reports.status IN ('accepted', 'finalized') OR reports.user_id = ? OR (reports.user_id IS NULL AND reports.submitted_by_name = ?) OR EXISTS (SELECT 1 FROM report_collaborators rc WHERE rc.report_id = reports.id AND rc.user_id = ?))";
    $params[] = (int)$user['id'];
    $params[] = (string)$user['full_name'];
    $params[] = (int)$user['id'];
}
$reportStmt = $pdo->prepare($reportSql . ' LIMIT 1');
$reportStmt->execute($params);
$report = $reportStmt->fetch();
$feedback = [];
if ($report) {
    $feedbackStmt = $pdo->prepare('SELECT * FROM report_feedback WHERE report_id = ? ORDER BY created_at DESC');
    $feedbackStmt->execute([$reportId]);
    $feedback = $feedbackStmt->fetchAll();
}
$isOwner = $report && ((int)($report['user_id'] ?? 0) === (int)$user['id'] || (empty($report['user_id']) && (string)($report['submitted_by_name'] ?? '') === (string)$user['full_name']));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($report['title'] ?? 'Report') ?></title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Report</h1><p>Individual report view</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if (!$report): ?>
      <article class="card">
        <h2>Report Not Available</h2>
        <p>This report could not be found, or you do not have permission to view it.</p>
        <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/reports.php')) ?>">Back to reports</a></p>
      </article>
    <?php else: ?>
      <article class="card report-detail-card">
        <div class="panel-heading">
          <h2><?= htmlspecialchars($report['title']) ?></h2>
          <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span>
        </div>
        <?= reportLifecycleHtml((string)$report['status']) ?>
        <p class="report-detail-body"><?= nl2br(htmlspecialchars($report['body'])) ?></p>
        <div class="report-detail-meta">
          <small>Submitted by <?= htmlspecialchars($report['submitter_name'] ?: 'Unknown') ?></small>
          <?php if (!empty($report['submitter_position'])): ?><small>Position: <?= htmlspecialchars($report['submitter_position']) ?></small><?php endif; ?>
          <?php if (!empty($report['submitter_sector'])): ?><small>Sector: <?= htmlspecialchars($report['submitter_sector']) ?></small><?php endif; ?>
          <?php if (!empty($report['deadline_label'])): ?><small><?= htmlspecialchars($report['deadline_label']) ?></small><?php endif; ?>
          <?php if (!empty($report['report_day'])): ?><small>Simulation Day <?= (int)$report['report_day'] ?></small><?php endif; ?>
          <?php if (!empty($report['is_late'])): ?><small class="error">Late submission</small><?php endif; ?>
        </div>
        <?php if (!empty($report['collaborated_roles'])): ?><p><strong>Collaborated with:</strong> <?= htmlspecialchars($report['collaborated_roles']) ?></p><?php endif; ?>
        <?php
          $collaboratorStmt = $pdo->prepare('SELECT u.id, u.full_name, u.profile_image_path, rc.position, rc.source FROM report_collaborators rc JOIN users u ON u.id = rc.user_id WHERE rc.report_id = ? ORDER BY u.full_name');
          $collaboratorStmt->execute([(int)$report['id']]);
          $reportCollaborators = $collaboratorStmt->fetchAll();
        ?>
        <?php $coordination = reportCoordination($pdo, (int)$report['id']); ?>
        <?php if ($coordination): ?>
          <p><strong>Coordinated in person with:</strong> <?= htmlspecialchars(implode(', ', array_map(static fn($row) => $row['full_name'] . (!empty($row['position']) ? ' (' . $row['position'] . ')' : ''), $coordination))) ?><?= !empty($coordination[0]['note']) ? ' — ' . htmlspecialchars($coordination[0]['note']) : '' ?></p>
        <?php endif; ?>
        <?php if ($reportCollaborators): ?>
          <div class="collaborator-chips" aria-label="Tagged collaborators">
            <strong>Tagged people:</strong>
            <?php foreach ($reportCollaborators as $collaborator): ?>
              <a class="person-chip" href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . (int)$collaborator['id'])) ?>"><?= avatarHtml($collaborator, 'sm') ?> <?= htmlspecialchars($collaborator['full_name']) ?><?= !empty($collaborator['position']) ? ' · ' . htmlspecialchars($collaborator['position']) : '' ?></a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?= reportEvidenceHtml($pdo, (int)$report['id']) ?>
        <?php if (($report['report_type'] ?? '') === 'aar'): ?><p><strong>After Action Report (AAR)</strong></p><?php endif; ?>
        <?php if (!empty($report['platform_feedback'])): ?>
          <section class="report-platform-feedback">
            <h3>Platform Feedback</h3>
            <p><?= nl2br(htmlspecialchars($report['platform_feedback'])) ?></p>
          </section>
        <?php endif; ?>
        <?php if (($isOwner && $report['status'] !== 'finalized') || (!$isOwner && canEditReport($pdo, $user, $report))): ?><p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/edit_report.php?id=' . (int)$report['id'])) ?>"><?= $isOwner ? 'Edit Report' : 'Edit with author' ?></a></p><?php endif; ?>
      </article>
      <section class="dashboard-panel report-review-panel">
        <h2>Review Feedback</h2>
        <?php if (!$feedback): ?><p class="empty-state">No review feedback has been added yet.</p><?php endif; ?>
        <?php foreach ($feedback as $item): ?>
          <article class="feedback-strip">
            <strong><?= htmlspecialchars($item['reviewer_name']) ?></strong>
            <p><?= nl2br(htmlspecialchars($item['feedback'])) ?></p>
            <small><?= htmlspecialchars($item['created_at']) ?></small>
          </article>
        <?php endforeach; ?>
      </section>
      <p><a href="<?= htmlspecialchars(appUrl('public/reports.php')) ?>">Back to reports</a></p>
    <?php endif; ?>
  </main>
</body>
</html>
