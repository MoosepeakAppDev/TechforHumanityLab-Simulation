<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['student', 'admin', 'red_team']);

// Every report this user wrote or is tagged on as a collaborator.
$scope = in_array($_GET['scope'] ?? '', ['authored', 'tagged'], true) ? (string)$_GET['scope'] : 'all';
[$participantSql, $participantParams] = reportParticipantCondition($pdo, $user, 'reports');
$sql = 'SELECT reports.*, (reports.user_id = ? OR (reports.user_id IS NULL AND reports.submitted_by_name = ?)) AS is_author, rc.source AS tag_source, adder.full_name AS tagged_by
    FROM reports
    LEFT JOIN report_collaborators rc ON rc.report_id = reports.id AND rc.user_id = ?
    LEFT JOIN users adder ON adder.id = rc.added_by_user_id
    WHERE (' . $participantSql . ' OR (reports.user_id IS NULL AND reports.submitted_by_name = ?))';
$params = array_merge([(int)$user['id'], (string)$user['full_name'], (int)$user['id']], $participantParams, [(string)$user['full_name']]);
$stmt = $pdo->prepare($sql . ' ORDER BY reports.created_at DESC');
$stmt->execute($params);
$allReports = $stmt->fetchAll();
$reports = array_values(array_filter($allReports, static function ($report) use ($scope) {
    $isAuthor = (int)$report['is_author'] === 1;
    return $scope === 'all' || ($scope === 'authored' && $isAuthor) || ($scope === 'tagged' && !$isAuthor);
}));
$authoredCount = count(array_filter($allReports, static fn($report) => (int)$report['is_author'] === 1));
$taggedCount = count($allReports) - $authoredCount;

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
    <nav class="channel-tabs" aria-label="Filter reports">
      <a class="<?= $scope === 'all' ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('public/my_reports.php')) ?>" <?= $scope === 'all' ? 'aria-current="page"' : '' ?>>All (<?= count($allReports) ?>)</a>
      <a class="<?= $scope === 'authored' ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('public/my_reports.php?scope=authored')) ?>" <?= $scope === 'authored' ? 'aria-current="page"' : '' ?>>Written by me (<?= $authoredCount ?>)</a>
      <a class="<?= $scope === 'tagged' ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('public/my_reports.php?scope=tagged')) ?>" <?= $scope === 'tagged' ? 'aria-current="page"' : '' ?>>Tagged as collaborator (<?= $taggedCount ?>)</a>
    </nav>
    <?php if (!$reports): ?><p class="empty-state"><?= $scope === 'tagged' ? 'Nobody has tagged you on a report yet.' : 'You have not written any reports yet.' ?></p><?php endif; ?>
    <?php foreach ($reports as $report): ?>
      <article class="card" id="report-<?= (int)$report['id'] ?>">
        <div class="panel-heading">
          <h2><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$report['id'])) ?>"><?= htmlspecialchars($report['title']) ?></a></h2>
          <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span>
        </div>
        <p class="report-relationship">
          <?php if ((int)$report['is_author'] === 1): ?>
            <span class="sector-tag">Written by you</span>
          <?php else: ?>
            <span class="sector-tag">You are tagged</span> by <?= htmlspecialchars((string)($report['submitted_by_name'] ?? 'another participant')) ?><?= $report['tag_source'] === 'direct' && !empty($report['tagged_by']) ? ' (added by ' . htmlspecialchars($report['tagged_by']) . ')' : ($report['tag_source'] === 'position' ? ' (tagged by role)' : '') ?>
          <?php endif; ?>
        </p>
        <?= reportLifecycleHtml((string)$report['status']) ?>
        <p><?= htmlspecialchars(mb_strimwidth(plainReportText((string)$report['body']), 0, 400, '…')) ?></p>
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
        <?php if ((int)$report['is_author'] === 1 ? $report['status'] !== 'finalized' : canEditReport($pdo, $user, $report)): ?><p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/edit_report.php?id=' . (int)$report['id'])) ?>"><?= (int)$report['is_author'] === 1 ? 'Edit Report' : 'Edit with author' ?></a></p><?php endif; ?>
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
