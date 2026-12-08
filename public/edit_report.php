<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['student', 'admin', 'red_team']);
$reportId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$message = '';
$messageClass = 'success';
$lockMessage = ($user['role'] === 'student') ? simulationWriteLockMessage($pdo, $user, 'edit_report') : null;
$currentDay = getCurrentSimulationDay($pdo);
$evidenceOptions = releasedReportEvidenceOptions($pdo, $currentDay);

$stmt = $pdo->prepare('SELECT * FROM reports WHERE id = ? AND (user_id = ? OR (user_id IS NULL AND submitted_by_name = ?)) LIMIT 1');
$stmt->execute([$reportId, (int)$user['id'], $user['full_name']]);
$report = $stmt->fetch();

if (!$report) {
    http_response_code(404);
} elseif (($report['status'] ?? '') === 'finalized') {
    $lockMessage = 'This report has been finalized and is now read-only.';
}

$selectedCollaborators = [];
$selectedEvidence = ['news' => [], 'injects' => []];
if ($report && !empty($report['collaborated_roles'])) {
    $selectedCollaborators = array_map('trim', explode(';', $report['collaborated_roles']));
}
if ($report) {
    $selectedEvidence = selectedReportEvidence($pdo, $reportId);
}

$collaborationOptions = array_values(array_unique(array_merge(simulationPositions($pdo), $selectedCollaborators)));
$panelInject = ($report && !empty($selectedEvidence['injects'])) ? releasedInject($pdo, (int)$selectedEvidence['injects'][0], $currentDay, true) : null;

if ($report && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $title = trim($_POST['title'] ?? '');
    $body = trim($_POST['body'] ?? '');
    $collaboratedRoles = array_values(array_filter(array_map('trim', (array)($_POST['collaborated_roles'] ?? [])), static function ($role) use ($collaborationOptions) {
        return in_array($role, $collaborationOptions, true);
    }));
    $collaboratedRolesText = implode('; ', array_unique($collaboratedRoles));
    $saveMode = $_POST['save_mode'] ?? 'submit';
    $nextStatus = ((string)$report['status'] === 'draft' && $saveMode === 'draft') ? 'draft' : 'submitted';
    $linkedNewsIds = (array)($_POST['linked_news_ids'] ?? []);
    $linkedInjectIds = (array)($_POST['linked_inject_ids'] ?? []);

    if ($lockMessage !== null) {
        $message = $lockMessage;
        $messageClass = 'error';
    } elseif ($title === '' || $body === '') {
        $message = 'Please provide both a title and a report body.';
        $messageClass = 'error';
    } elseif (reportEditIsNoop($pdo, $report, $title, $body, $collaboratedRolesText, $nextStatus, $linkedNewsIds, $linkedInjectIds)) {
        // Double click or resubmitting an unchanged form: nothing to do, and no
        // second version, point, notification or alert.
        $message = $nextStatus === 'submitted' ? 'This report is already submitted and has no new changes.' : 'Draft already saved.';
    } else {
        saveReportVersion($pdo, $reportId, $user);
        $updateStmt = $pdo->prepare("UPDATE reports SET title = ?, body = ?, collaborated_roles = ?, status = ?, updated_at = NOW() WHERE id = ?");
        $updateStmt->execute([$title, $body, $collaboratedRolesText, $nextStatus, $reportId]);
        syncReportEvidenceLinks($pdo, $reportId, $linkedNewsIds, $linkedInjectIds);
        syncReportCollaborators($pdo, $reportId, $user);
        clearAutosaveDraft($pdo, (int)$user['id'], 'report:edit:' . $reportId);
        if ($nextStatus === 'submitted') {
            awardPoint($pdo, $user, 'report_updated', $reportId);
            logActivity($pdo, 'report_updated', 'Report submitted for review: ' . $title, $body, $user, 'public/reports.php');
            notifyRoles($pdo, ['admin', 'red_team'], 'Report submitted for review', $title . ' was submitted by ' . $user['full_name'] . '.', 'public/red_team_queue.php', (int)$user['id']);
            raiseInstructorAlert($pdo, 'report_resubmitted:' . $reportId . ':' . date('YmdHis'), 'report_submitted', 'Report submitted', $title . ' was submitted by ' . $user['full_name'] . ' after editing.', 'info', 'public/red_team_queue.php');
            $message = 'Report submitted and returned to the review queue.';
        } else {
            logActivity($pdo, 'report_drafted', 'Report draft updated: ' . $title, null, $user, 'public/my_reports.php');
            $message = 'Draft updated.';
        }

        $stmt->execute([$reportId, (int)$user['id'], $user['full_name']]);
        $report = $stmt->fetch();
        $selectedCollaborators = $collaboratedRoles;
        $selectedEvidence = selectedReportEvidence($pdo, $reportId);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Edit Report</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Edit Report</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if (!$report): ?>
      <p class="error">Report not found, or you do not have permission to edit it.</p>
    <?php else: ?>
      <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php endif; ?>
      <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
      <div class="report-workspace<?= $panelInject ? ' has-panel' : '' ?>">
      <?= $panelInject ? incidentPanelHtml($pdo, $panelInject) : '' ?>
      <form method="post" class="card" data-submit-once<?= $lockMessage ? '' : autosaveFormAttributes($pdo, $user, 'report:edit:' . (int)$report['id']) ?>>
        <?= csrfField() ?>
        <input type="hidden" name="id" value="<?= (int)$report['id'] ?>">
        <label>Title</label>
        <input type="text" name="title" value="<?= htmlspecialchars($report['title']) ?>" required>
        <?php if (($report['report_type'] ?? '') === 'aar'): ?>
          <h2>After Action Report (AAR)</h2>
          <ul><?php foreach (afterActionReportQuestions() as $question): ?><li><?= htmlspecialchars($question) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
        <label>Report body</label>
        <textarea name="body" rows="8" required><?= htmlspecialchars($report['body']) ?></textarea>
        <label>Collaborating roles</label>
        <p class="form-note">Select any simulation roles you worked with while preparing this report.</p>
        <div class="checkbox-grid collaborator-grid">
          <?php foreach ($collaborationOptions as $position): ?>
            <label class="checkbox-row reset-option">
              <input type="checkbox" name="collaborated_roles[]" value="<?= htmlspecialchars($position) ?>" <?= in_array($position, $selectedCollaborators, true) ? 'checked' : '' ?>>
              <span><?= htmlspecialchars($position) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <h3>Linked Evidence</h3>
        <p class="form-note">Select the released news articles and map incidents this report responds to or uses as evidence.</p>
        <div class="evidence-picker-grid">
          <section>
            <h4>News Articles</h4>
            <?php if (!$evidenceOptions['news']): ?><p class="empty-state">No news articles have been released yet.</p><?php endif; ?>
            <?php foreach ($evidenceOptions['news'] as $item): ?>
              <label class="checkbox-row reset-option">
                <input type="checkbox" name="linked_news_ids[]" value="<?= (int)$item['id'] ?>" <?= in_array((int)$item['id'], $selectedEvidence['news'], true) ? 'checked' : '' ?>>
                <span>Day <?= (int)$item['release_day'] ?> · <?= htmlspecialchars($item['headline']) ?><?= !empty($item['source_date']) ? ' · ' . htmlspecialchars($item['source_date']) : '' ?></span>
              </label>
            <?php endforeach; ?>
          </section>
          <section>
            <h4>Map Incidents</h4>
            <?php if (!$evidenceOptions['injects']): ?><p class="empty-state">No map incidents have been released yet.</p><?php endif; ?>
            <?php foreach ($evidenceOptions['injects'] as $item): ?>
              <label class="checkbox-row reset-option">
                <input type="checkbox" name="linked_inject_ids[]" value="<?= (int)$item['id'] ?>" <?= in_array((int)$item['id'], $selectedEvidence['injects'], true) ? 'checked' : '' ?>>
                <span>Day <?= (int)$item['release_day'] ?> · <?= htmlspecialchars($item['title']) ?> · <?= htmlspecialchars($item['location']) ?></span>
              </label>
            <?php endforeach; ?>
          </section>
        </div>
        <p class="form-note"><?= $report['status'] === 'draft' ? 'Save as draft to keep working, or submit when ready for red team review.' : ($report['status'] === 'finalized' ? 'This report is finalized and cannot be edited.' : 'Saving changes returns this report to Submitted status for red team review.') ?></p>
        <div class="inline-actions">
          <button type="submit" name="save_mode" value="submit" <?= $lockMessage ? 'disabled' : '' ?>><?= $report['status'] === 'draft' ? 'Submit Report' : 'Save Changes' ?></button>
          <?php if ($report['status'] === 'draft'): ?>
            <button type="submit" name="save_mode" value="draft" <?= $lockMessage ? 'disabled' : '' ?>>Save Draft</button>
          <?php endif; ?>
        </div>
      </form>
      </div>
    <?php endif; ?>
  </main>
</body>
</html>
