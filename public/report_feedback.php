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
$lockMessage = (($user['role'] ?? '') !== 'admin' && getSimulationState($pdo) === 'complete') ? 'The simulation is complete and archived in read-only mode.' : null;
$message = '';
$messageClass = 'success';
$rubricCriteria = activeRubricCriteria($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $reportId = (int)($_POST['report_id'] ?? 0);
    $feedback = trim($_POST['feedback'] ?? '');
    $status = trim($_POST['status'] ?? '');
    $addToTimeline = !empty($_POST['add_to_timeline']);
    $rubricFields = ['accuracy', 'timeliness', 'collaboration', 'clarity', 'evidence_use'];
    $rubricScores = [];
    foreach ($rubricFields as $field) {
        $rubricScores[$field] = (int)($_POST[$field] ?? 0);
    }
    $validRubric = count(array_filter($rubricScores, static function ($score) {
        return $score >= 1 && $score <= 5;
    })) === count($rubricScores);
    $rubricComments = trim($_POST['rubric_comments'] ?? '');
    $criterionScores = (array)($_POST['criterion_scores'] ?? []);

    $refusal = reviewRefusalReason($user, reviewContextForReport($pdo, $reportId));
    if ($lockMessage !== null) {
        $message = $lockMessage;
        $messageClass = 'error';
    } elseif ($refusal !== null) {
        $message = $refusal;
        $messageClass = 'error';
    } elseif ($reportId > 0 && $feedback !== '') {
        $stmt = $pdo->prepare('INSERT INTO report_feedback (report_id, reviewer_name, feedback) VALUES (?, ?, ?)');
        $stmt->execute([$reportId, $user['full_name'], $feedback]);
        if ($validRubric) {
            $rubricStmt = $pdo->prepare('INSERT INTO report_rubric_scores (report_id, reviewer_id, reviewer_name, accuracy, timeliness, collaboration, clarity, evidence_use, comments) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $rubricStmt->execute([
                $reportId,
                (int)$user['id'],
                $user['full_name'],
                $rubricScores['accuracy'],
                $rubricScores['timeliness'],
                $rubricScores['collaboration'],
                $rubricScores['clarity'],
                $rubricScores['evidence_use'],
                $rubricComments === '' ? null : $rubricComments,
            ]);
        }
        if ($rubricCriteria) {
            $itemStmt = $pdo->prepare('INSERT INTO report_rubric_score_items (report_id, reviewer_id, reviewer_name, criterion_id, criterion_label, score, max_score, weight, comments) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($rubricCriteria as $criterion) {
                $criterionId = (int)$criterion['id'];
                $score = (float)($criterionScores[$criterionId] ?? 0);
                $maxScore = max(1, (int)$criterion['max_score']);
                if ($score < 0 || $score > $maxScore) {
                    continue;
                }
                $itemStmt->execute([
                    $reportId,
                    (int)$user['id'],
                    $user['full_name'],
                    $criterionId,
                    $criterion['label'],
                    $score,
                    $maxScore,
                    (float)$criterion['weight'],
                    $rubricComments === '' ? null : $rubricComments,
                ]);
            }
        }
        $previousStatusStmt = $pdo->prepare('SELECT status FROM reports WHERE id = ? LIMIT 1');
        $previousStatusStmt->execute([$reportId]);
        $previousStatus = (string)$previousStatusStmt->fetchColumn();
        if (in_array($status, array_keys(reportStatuses()), true)) {
            $statusStmt = $pdo->prepare('UPDATE reports SET status = ? WHERE id = ?');
            $statusStmt->execute([$status, $reportId]);
            if (in_array($status, ['accepted', 'finalized'], true)) {
              generateMapIntensityKml($pdo);
            }
        }
        $reportStmt = $pdo->prepare('SELECT title, body FROM reports WHERE id = ? LIMIT 1');
        $reportStmt->execute([$reportId]);
        $report = $reportStmt->fetch();
        $reportTitle = (string)($report['title'] ?? '');
        logActivity($pdo, 'report_feedback', 'Feedback added' . ($reportTitle !== '' ? ': ' . $reportTitle : ''), $feedback, $user, 'public/report_feedback.php?report_id=' . $reportId);
        if (in_array($status, ['accepted', 'finalized'], true) && $addToTimeline && $reportTitle !== '') {
            addTimelineEvent($pdo, 'Report ' . reportStatusLabel($status) . ': ' . $reportTitle, (string)($report['body'] ?? ''));
            logActivity($pdo, 'timeline_event', 'Timeline event added: Report ' . reportStatusLabel($status) . ': ' . $reportTitle, (string)($report['body'] ?? ''), $user, 'public/timeline.php');
        }
        if (in_array($status, array_keys(reportStatuses()), true) && $status !== $previousStatus) {
            notifyReportStatusChange($pdo, $reportId, $status, $reportTitle, $feedback);
        } else {
            notifyUsers($pdo, array_unique(array_merge(reportOwnerIds($pdo, $reportId), reportCollaboratorIds($pdo, $reportId))), 'New feedback on a report', ($reportTitle !== '' ? $reportTitle . ': ' : '') . $feedback, 'public/report_view.php?id=' . $reportId, 'report_status');
        }
        if ($status === 'needs_revision') {
            raiseInstructorAlert($pdo, 'revision_requested:' . $reportId . ':' . date('YmdHis'), 'revision_requested', 'Red team requested revision', ($reportTitle !== '' ? $reportTitle . ': ' : '') . $feedback, 'warning', 'public/red_team_queue.php');
        }
        $message = 'Feedback and rubric score saved.';
    } else {
        $message = 'Please provide feedback before submitting.';
        $messageClass = 'error';
    }
}

$reportId = (int)($_GET['report_id'] ?? 0);
$stmt = $pdo->prepare('SELECT r.*, u.role AS author_role FROM reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ?');
$stmt->execute([$reportId]);
$report = $stmt->fetch();
$viewRefusal = $report ? reviewRefusalReason($user, $report) : null;

$stmt = $pdo->prepare('SELECT * FROM report_feedback WHERE report_id = ? ORDER BY created_at DESC');
$stmt->execute([$reportId]);
$feedbackItems = $stmt->fetchAll();

$stmt = $pdo->prepare('SELECT * FROM report_rubric_scores WHERE report_id = ? ORDER BY created_at DESC');
$stmt->execute([$reportId]);
$rubricItems = $stmt->fetchAll();

$stmt = $pdo->prepare('SELECT * FROM report_rubric_score_items WHERE report_id = ? ORDER BY created_at DESC, criterion_label ASC');
$stmt->execute([$reportId]);
$configuredRubricItems = $stmt->fetchAll();

$stmt = $pdo->prepare('SELECT * FROM report_versions WHERE report_id = ? ORDER BY version_number DESC');
$stmt->execute([$reportId]);
$versionItems = $stmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Report Feedback</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Report Feedback</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php endif; ?>
    <?php if ($message && $message !== $lockMessage): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <?php if ($report): ?>
      <article class="card">
        <h3><?= htmlspecialchars($report['title']) ?></h3>
        <?= renderReportText($report['body']) ?>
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
        <p><strong>Status:</strong> <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span></p>
        <?= reportLifecycleHtml((string)$report['status']) ?>
        <?php if (($user['role'] ?? '') === 'admin'): ?>
          <p><a href="<?= htmlspecialchars(appUrl('public/observer_notes.php?target_type=report&target_id=' . (int)$report['id'])) ?>">Add observer note</a></p>
        <?php endif; ?>
      </article>
      <?php if ($viewRefusal !== null): ?>
      <p class="card form-note"><?= htmlspecialchars($viewRefusal) ?></p>
      <?php else: ?>
      <form method="post" class="card">
        <?= csrfField() ?>
        <input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>">
        <label>Feedback</label>
        <textarea name="feedback" rows="5" required></textarea>
        <label>Update status</label>
        <select name="status">
          <option value="" selected>Leave status unchanged</option>
          <?php foreach (reportStatuses() as $statusValue => $statusLabel): ?>
            <option value="<?= htmlspecialchars($statusValue) ?>"><?= htmlspecialchars($statusLabel) ?></option>
          <?php endforeach; ?>
        </select>
        <label class="checkbox-row">
          <input type="checkbox" name="add_to_timeline" value="1" checked>
          Add accepted/finalized report to timeline
        </label>
        <h3>Rubric Score</h3>
        <?php if ($rubricCriteria): ?>
          <div class="rubric-grid">
            <?php foreach ($rubricCriteria as $criterion): ?>
              <label><?= htmlspecialchars($criterion['label']) ?>
                <select name="criterion_scores[<?= (int)$criterion['id'] ?>]">
                  <?php for ($score = 0; $score <= (int)$criterion['max_score']; $score++): ?>
                    <option value="<?= $score ?>" <?= $score === min(3, (int)$criterion['max_score']) ? 'selected' : '' ?>><?= $score ?> / <?= (int)$criterion['max_score'] ?></option>
                  <?php endfor; ?>
                </select>
                <small>Weight <?= htmlspecialchars((string)$criterion['weight']) ?></small>
              </label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <h3>Legacy Score Fields</h3>
        <div class="rubric-grid">
          <?php foreach (['accuracy' => 'Accuracy', 'timeliness' => 'Timeliness', 'collaboration' => 'Collaboration', 'clarity' => 'Clarity', 'evidence_use' => 'Use of evidence/news/injects'] as $field => $label): ?>
            <label><?= htmlspecialchars($label) ?>
              <select name="<?= htmlspecialchars($field) ?>">
                <?php for ($score = 1; $score <= 5; $score++): ?>
                  <option value="<?= $score ?>" <?= $score === 3 ? 'selected' : '' ?>><?= $score ?></option>
                <?php endfor; ?>
              </select>
            </label>
          <?php endforeach; ?>
        </div>
        <label>Rubric comments</label>
        <textarea name="rubric_comments" rows="3"></textarea>
        <button type="submit" <?= $lockMessage ? 'disabled' : '' ?>>Submit Feedback</button>
      </form>
      <?php endif; ?>
      <?php if ($configuredRubricItems): ?>
        <section class="card">
          <h3>Configured Rubric Scores</h3>
          <div class="feedback-strip">
            <?php foreach ($configuredRubricItems as $score): ?>
              <div>
                <strong><?= htmlspecialchars($score['reviewer_name']) ?> · <?= htmlspecialchars($score['criterion_label']) ?></strong>
                <p><?= htmlspecialchars((string)$score['score']) ?> / <?= (int)$score['max_score'] ?> · weight <?= htmlspecialchars((string)$score['weight']) ?></p>
                <?php if (!empty($score['comments'])): ?><p><?= htmlspecialchars($score['comments']) ?></p><?php endif; ?>
                <small><?= htmlspecialchars($score['created_at']) ?></small>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endif; ?>
      <?php if ($rubricItems): ?>
        <section class="card">
          <h3>Rubric Scores</h3>
          <div class="feedback-strip">
            <?php foreach ($rubricItems as $score): ?>
              <div>
                <strong><?= htmlspecialchars($score['reviewer_name']) ?></strong>
                <p>
                  Accuracy <?= (int)$score['accuracy'] ?> · Timeliness <?= (int)$score['timeliness'] ?> · Collaboration <?= (int)$score['collaboration'] ?> · Clarity <?= (int)$score['clarity'] ?> · Evidence <?= (int)$score['evidence_use'] ?>
                </p>
                <?php if (!empty($score['comments'])): ?><p><?= htmlspecialchars($score['comments']) ?></p><?php endif; ?>
                <small><?= htmlspecialchars($score['created_at']) ?></small>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endif; ?>
      <?php if ($versionItems): ?>
        <section class="card">
          <h3>Report Version History</h3>
          <div class="feedback-strip">
            <?php foreach ($versionItems as $version): ?>
              <div>
                <strong>Version <?= (int)$version['version_number'] ?> · <?= htmlspecialchars($version['title']) ?></strong>
                <?= renderReportText($version['body']) ?>
                <?php if (!empty($version['collaborated_roles'])): ?><small>Collaborated with: <?= htmlspecialchars($version['collaborated_roles']) ?></small><br><?php endif; ?>
                <small><?= htmlspecialchars(reportStatusLabel($version['status'])) ?> · Saved <?= htmlspecialchars($version['created_at']) ?><?= !empty($version['edited_by_name']) ? ' by ' . htmlspecialchars($version['edited_by_name']) : '' ?></small>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endif; ?>
      <?php foreach ($feedbackItems as $item): ?>
        <article class="card">
          <strong><?= htmlspecialchars($item['reviewer_name']) ?></strong>
          <p><?= htmlspecialchars($item['feedback']) ?></p>
          <small><?= htmlspecialchars($item['created_at']) ?></small>
        </article>
      <?php endforeach; ?>
    <?php else: ?>
      <p class="error">No report found.</p>
    <?php endif; ?>
  </main>
</body>
</html>
