<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['student', 'admin', 'red_team']);

$stmt = $pdo->prepare('SELECT * FROM reports WHERE user_id = ? OR (user_id IS NULL AND submitted_by_name = ?) ORDER BY created_at DESC');
$stmt->execute([$user['id'], $user['full_name']]);
$reports = $stmt->fetchAll();

$feedbackStmt = $pdo->prepare('SELECT * FROM report_feedback WHERE report_id = ? ORDER BY created_at DESC');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>My Reports</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>My Reports</h1>
      <p>Submission status and red team feedback</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if (($_GET['submitted'] ?? '') === '1' && ($_GET['duplicate'] ?? '') === '1'): ?><p class="success" role="status">This report was already submitted, so no duplicate was created. It is shown below.</p><?php elseif (($_GET['submitted'] ?? '') === '1'): ?><p class="success" role="status">Your report was submitted and is now available below for review.</p><?php endif; ?>
    <?php if (!$reports): ?><p class="empty-state">You have not submitted any reports yet.</p><?php endif; ?>
    <?php foreach ($reports as $report): ?>
      <article class="card" id="report-<?= (int)$report['id'] ?>">
        <div class="panel-heading">
          <h2><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$report['id'])) ?>"><?= htmlspecialchars($report['title']) ?></a></h2>
          <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span>
        </div>
        <?= reportLifecycleHtml((string)$report['status']) ?>
        <p><?= htmlspecialchars($report['body']) ?></p>
        <small><?= $report['status'] === 'draft' ? 'Created' : 'Submitted' ?> <?= htmlspecialchars($report['created_at']) ?></small><br>
        <?php if (!empty($report['deadline_label']) || !empty($report['report_day'])): ?>
          <small>
            <?= !empty($report['deadline_label']) ? htmlspecialchars($report['deadline_label']) : 'No deadline window' ?>
            <?= !empty($report['report_day']) ? ' · submitted on Day ' . (int)$report['report_day'] : '' ?>
            <?= !empty($report['is_late']) ? ' · LATE' : '' ?>
          </small><br>
        <?php endif; ?>
        <?php if (!empty($report['updated_at'])): ?><small>Updated <?= htmlspecialchars($report['updated_at']) ?></small><br><?php endif; ?>
        <?php if (!empty($report['submitter_role']) || !empty($report['submitter_position']) || !empty($report['submitter_sector'])): ?>
          <small>
            Submitter context:
            <?= !empty($report['submitter_role']) ? htmlspecialchars($report['submitter_role']) : 'Role not logged' ?>
            <?= !empty($report['submitter_position']) ? ' · ' . htmlspecialchars($report['submitter_position']) : '' ?>
            <?= !empty($report['submitter_sector']) ? ' · ' . htmlspecialchars($report['submitter_sector']) : '' ?>
          </small><br>
        <?php endif; ?>
        <?php if (!empty($report['collaborated_roles'])): ?><small>Collaborated with: <?= htmlspecialchars($report['collaborated_roles']) ?></small><?php endif; ?>
        <?= reportEvidenceHtml($pdo, (int)$report['id']) ?>
        <?php if ($report['status'] !== 'finalized'): ?><p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/edit_report.php?id=' . (int)$report['id'])) ?>">Edit Report</a></p><?php endif; ?>
        <?php $feedbackStmt->execute([(int)$report['id']]); $feedbackItems = $feedbackStmt->fetchAll(); ?>
        <section class="feedback-strip">
          <h3>Review Feedback</h3>
          <?php if (!$feedbackItems): ?><p class="empty-state">No feedback has been added yet.</p><?php endif; ?>
          <?php foreach ($feedbackItems as $feedback): ?>
            <div>
              <strong><?= htmlspecialchars($feedback['reviewer_name']) ?></strong>
              <p><?= htmlspecialchars($feedback['feedback']) ?></p>
              <small><?= htmlspecialchars($feedback['created_at']) ?></small>
            </div>
          <?php endforeach; ?>
        </section>
      </article>
    <?php endforeach; ?>
  </main>
</body>
</html>
