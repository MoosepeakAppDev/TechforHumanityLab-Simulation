<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin', 'red_team']);
$allowedStatuses = array_keys(reportStatuses());
$lockMessage = (($user['role'] ?? '') !== 'admin' && getSimulationState($pdo) === 'complete') ? 'The simulation is complete and archived in read-only mode.' : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $id = (int)($_POST['id'] ?? 0);
    $status = trim($_POST['status'] ?? 'submitted');
    $addToTimeline = !empty($_POST['add_to_timeline']);
    $ownerStmt = $pdo->prepare('SELECT user_id FROM reports WHERE id = ? LIMIT 1');
    $ownerStmt->execute([$id]);
    if (!canReviewReport($user, ['user_id' => $ownerStmt->fetchColumn()])) {
        http_response_code(403);
        exit('You cannot review your own submission.');
    }
    if ($lockMessage === null && in_array($status, $allowedStatuses, true)) {
        $reportStmt = $pdo->prepare('SELECT title, body, status FROM reports WHERE id = ? LIMIT 1');
        $reportStmt->execute([$id]);
        $report = $reportStmt->fetch();
        $reportTitle = (string)($report['title'] ?? '');
        $previousStatus = (string)($report['status'] ?? '');
        $stmt = $pdo->prepare('UPDATE reports SET status = ? WHERE id = ?');
        $stmt->execute([$status, $id]);
        if (in_array($status, ['accepted', 'finalized'], true)) {
          generateMapIntensityKml($pdo);
        }
        if ($reportTitle !== '') {
            logActivity($pdo, 'report_reviewed', 'Report ' . reportStatusLabel($status) . ': ' . $reportTitle, null, $user, 'public/review_reports.php');
            if (in_array($status, ['accepted', 'finalized'], true) && $addToTimeline) {
                addTimelineEvent($pdo, 'Report ' . reportStatusLabel($status) . ': ' . $reportTitle, (string)($report['body'] ?? ''));
                logActivity($pdo, 'timeline_event', 'Timeline event added: Report ' . reportStatusLabel($status) . ': ' . $reportTitle, (string)($report['body'] ?? ''), $user, 'public/timeline.php');
            }
            if ($status !== $previousStatus) {
                notifyReportStatusChange($pdo, $id, $status, $reportTitle);
            }
            if ($status === 'needs_revision') {
                raiseInstructorAlert($pdo, 'revision_requested:' . $id . ':' . date('YmdHis'), 'revision_requested', 'Red team requested revision', $reportTitle . ' was returned for revision.', 'warning', 'public/red_team_queue.php');
            }
        }
    }
}

$stmt = $pdo->query("SELECT reports.*, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name FROM reports LEFT JOIN users ON users.id = reports.user_id ORDER BY CASE reports.status WHEN 'draft' THEN 1 WHEN 'submitted' THEN 2 WHEN 'under_review' THEN 3 WHEN 'needs_revision' THEN 4 WHEN 'accepted' THEN 5 WHEN 'rejected' THEN 6 WHEN 'finalized' THEN 7 ELSE 8 END, reports.created_at DESC");
$reports = $stmt->fetchAll();
$feedbackStmt = $pdo->prepare('SELECT * FROM report_feedback WHERE report_id = ? ORDER BY created_at DESC LIMIT 2');
$versionCountStmt = $pdo->prepare('SELECT COUNT(*) FROM report_versions WHERE report_id = ?');
$rubricAvgStmt = $pdo->prepare('SELECT AVG((accuracy + timeliness + collaboration + clarity + evidence_use) / 5) AS avg_score, COUNT(*) AS score_count FROM report_rubric_scores WHERE report_id = ?');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Review Reports</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Review Reports</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php endif; ?>
    <?php foreach ($reports as $report): ?>
      <article class="card">
        <h3><?= htmlspecialchars($report['title']) ?></h3>
        <?= renderReportText($report['body']) ?>
        <?php if (!empty($report['submitter_name'])): ?><p><strong>Submitted by:</strong> <?= htmlspecialchars($report['submitter_name']) ?></p><?php endif; ?>
        <?php if (!empty($report['submitter_role']) || !empty($report['submitter_position']) || !empty($report['submitter_sector'])): ?>
          <p><strong>Submitter context:</strong>
            <?= !empty($report['submitter_role']) ? htmlspecialchars($report['submitter_role']) : 'Role not logged' ?>
            <?= !empty($report['submitter_position']) ? ' · ' . htmlspecialchars($report['submitter_position']) : '' ?>
            <?= !empty($report['submitter_sector']) ? ' · ' . htmlspecialchars($report['submitter_sector']) : '' ?>
          </p>
        <?php endif; ?>
        <?php if (!empty($report['collaborated_roles'])): ?><p><strong>Collaborated with:</strong> <?= htmlspecialchars($report['collaborated_roles']) ?></p><?php endif; ?>
        <?= reportEvidenceHtml($pdo, (int)$report['id']) ?>
        <?php if (!empty($report['assigned_reviewer_name'])): ?><p><strong>Assigned reviewer:</strong> <?= htmlspecialchars($report['assigned_reviewer_name']) ?></p><?php endif; ?>
        <?php if (!empty($report['deadline_label']) || !empty($report['report_day'])): ?>
          <p><strong>Deadline:</strong>
            <?= !empty($report['deadline_label']) ? htmlspecialchars($report['deadline_label']) : 'No deadline window' ?>
            <?= !empty($report['report_day']) ? ' · submitted on Day ' . (int)$report['report_day'] : '' ?>
            <?= !empty($report['is_late']) ? ' · <span class="status-badge status-needs_revision">Late</span>' : '' ?>
          </p>
        <?php endif; ?>
        <p><strong>Current status:</strong> <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span></p>
        <?= reportLifecycleHtml((string)$report['status']) ?>
        <?php $versionCountStmt->execute([(int)$report['id']]); $versionCount = (int)$versionCountStmt->fetchColumn(); ?>
        <?php $rubricAvgStmt->execute([(int)$report['id']]); $rubricSummary = $rubricAvgStmt->fetch(); ?>
        <p>
          <small>
            <?= $versionCount ?> saved version<?= $versionCount === 1 ? '' : 's' ?>
            · <?= (int)($rubricSummary['score_count'] ?? 0) ?> rubric score<?= (int)($rubricSummary['score_count'] ?? 0) === 1 ? '' : 's' ?>
            <?= (int)($rubricSummary['score_count'] ?? 0) > 0 ? ' · avg ' . number_format((float)$rubricSummary['avg_score'], 1) . '/5' : '' ?>
          </small>
        </p>
        <p><a href="<?= htmlspecialchars(appUrl('public/report_feedback.php?report_id=' . (int)$report['id'])) ?>">Add feedback</a></p>
        <?php $feedbackStmt->execute([(int)$report['id']]); $feedbackItems = $feedbackStmt->fetchAll(); ?>
        <?php if ($feedbackItems): ?>
          <div class="feedback-strip">
            <?php foreach ($feedbackItems as $feedback): ?>
              <div>
                <strong><?= htmlspecialchars($feedback['reviewer_name']) ?></strong>
                <p><?= htmlspecialchars($feedback['feedback']) ?></p>
                <small><?= htmlspecialchars($feedback['created_at']) ?></small>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if (!canReviewReport($user, $report)): ?>
          <p class="form-note">This is your own submission, so another reviewer must review it.</p>
        <?php else: ?>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="id" value="<?= (int)$report['id'] ?>">
          <select name="status">
            <?php foreach (reportStatuses() as $statusValue => $statusLabel): ?>
              <option value="<?= htmlspecialchars($statusValue) ?>" <?= $report['status'] === $statusValue ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
            <?php endforeach; ?>
          </select>
          <label class="checkbox-row">
            <input type="checkbox" name="add_to_timeline" value="1" checked>
            Add accepted/finalized report to timeline
          </label>
          <button type="submit" <?= $lockMessage ? 'disabled' : '' ?>>Update</button>
        </form>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </main>
</body>
</html>
