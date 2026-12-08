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
$lockMessage = simulationWriteLockMessage($pdo, $user, 'edit_report');
$currentDay = getCurrentSimulationDay($pdo);
$evidenceOptions = releasedReportEvidenceOptions($pdo, $currentDay);

$stmt = $pdo->prepare('SELECT * FROM reports WHERE id = ? LIMIT 1');
$stmt->execute([$reportId]);
$report = $stmt->fetch() ?: null;
$isAuthor = $report && ((int)($report['user_id'] ?? 0) === (int)$user['id'] || (empty($report['user_id']) && (string)$report['submitted_by_name'] === (string)$user['full_name']));
// Tagged collaborators may edit only when collaborative editing is switched on.
if ($report && !$isAuthor && !canEditReport($pdo, $user, $report)) {
    $report = null;
}
$isCoEditor = $report && !$isAuthor;
$conflict = null;
$formTitle = $report['title'] ?? '';
$formBody = $report['body'] ?? '';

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

    $baseHash = (string)($_POST['base_hash'] ?? '');
    if ($lockMessage !== null) {
        $message = $lockMessage;
        $messageClass = 'error';
    } elseif ($baseHash !== '' && !hash_equals(reportContentHash($report), $baseHash)) {
        // Someone else (or another tab) saved since this form was opened. Do not
        // overwrite silently: keep this user's text and ask them to confirm.
        $conflict = [
            'by' => (string)($report['last_edited_by_name'] ?: 'Someone'),
            'at' => (string)($report['updated_at'] ?? ''),
        ];
        $formTitle = $title;
        $formBody = $body;
        $selectedCollaborators = $collaboratedRoles;
        $selectedEvidence = ['news' => array_map('intval', $linkedNewsIds), 'injects' => array_map('intval', $linkedInjectIds)];
        $message = $conflict['by'] . ' saved a newer version of this report' . ($conflict['at'] !== '' ? ' at ' . $conflict['at'] : '') . ' while you were editing. Your text is still below and has not been saved. Review the current version, then save again to replace it.';
        $messageClass = 'error';
    } elseif ($title === '' || $body === '') {
        $message = 'Please provide both a title and a report body.';
        $messageClass = 'error';
    } elseif (reportEditIsNoop($pdo, $report, $title, $body, $collaboratedRolesText, $nextStatus, $linkedNewsIds, $linkedInjectIds) && !coordinationChanged($pdo, $report, $isAuthor)) {
        // Double click or resubmitting an unchanged form: nothing to do, and no
        // second version, point, notification or alert.
        $message = $nextStatus === 'submitted' ? 'This report is already submitted and has no new changes.' : 'Draft already saved.';
    } else {
        saveReportVersion($pdo, $reportId, $user);
        $updateStmt = $pdo->prepare("UPDATE reports SET title = ?, body = ?, collaborated_roles = ?, status = ?, updated_at = NOW(), last_edited_by_user_id = ?, last_edited_by_name = ? WHERE id = ?");
        $updateStmt->execute([$title, $body, $collaboratedRolesText, $nextStatus, (int)$user['id'], $user['full_name'], $reportId]);
        if ($isCoEditor) {
            notifyUsers($pdo, reportOwnerIds($pdo, $reportId), $user['full_name'] . ' edited your report', $title, 'public/report_view.php?id=' . $reportId, 'collaborator');
        }
        syncReportEvidenceLinks($pdo, $reportId, $linkedNewsIds, $linkedInjectIds);
        syncReportCollaborators($pdo, $reportId, $user);
        if ($isAuthor && ($report['report_type'] ?? 'incident') !== 'aar') {
            saveReportCoordination($pdo, $reportId, $user, array_map('intval', (array)($_POST['coordination_user_ids'] ?? [])), (string)($_POST['coordination_note'] ?? ''));
        }
        creditReportContributors($pdo, $reportId);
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

        $stmt->execute([$reportId]);
        $report = $stmt->fetch();
        $formTitle = $report['title'];
        $formBody = $report['body'];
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
      <div class="report-workspace">
      <div class="report-side">
        <?= $panelInject ? incidentPanelHtml($pdo, $panelInject) : '' ?>
        <?= savedNotesPanelHtml($pdo, $user, 'report-body') ?>
      </div>
      <form method="post" class="card" data-submit-once<?= $lockMessage ? '' : autosaveFormAttributes($pdo, $user, 'report:edit:' . (int)$report['id']) ?>>
        <?= csrfField() ?>
        <input type="hidden" name="id" value="<?= (int)$report['id'] ?>">
        <input type="hidden" name="base_hash" value="<?= htmlspecialchars(reportContentHash($report)) ?>">
        <p class="editing-presence" data-edit-presence data-report-id="<?= (int)$report['id'] ?>" role="status" aria-live="polite" hidden></p>
        <?php if ($isCoEditor): ?><p class="form-note">You are editing <?= htmlspecialchars((string)$report['submitted_by_name']) ?>’s report as a tagged collaborator. The author is notified when you save.</p><?php endif; ?>
        <?php if ($conflict): ?><p><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$report['id'])) ?>" target="_blank" rel="noopener">View the current saved version<span class="visually-hidden"> (opens in a new tab)</span></a></p><?php endif; ?>
        <label>Title</label>
        <input type="text" name="title" value="<?= htmlspecialchars($formTitle) ?>" required>
        <?php if (($report['report_type'] ?? '') === 'aar'): ?>
          <h2>After Action Report (AAR)</h2>
          <ul><?php foreach (afterActionReportQuestions() as $question): ?><li><?= htmlspecialchars($question) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
        <label>Report body</label>
        <textarea id="report-body" name="body" rows="12" required data-format-toolbar aria-describedby="format-help"><?= htmlspecialchars($formBody) ?></textarea>
        <p id="format-help" class="form-note">Formatting: **bold**, _italic_, “## ” heading, “- ” bullet, “1. ” numbered item. Shortcuts: Ctrl/⌘+B, Ctrl/⌘+I.</p>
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
        <?php if ($isAuthor && ($report['report_type'] ?? 'incident') !== 'aar'): ?>
          <?php
            $existingCoordination = reportCoordination($pdo, (int)$report['id']);
            $coordinationSelected = $conflict ? array_map('intval', (array)($_POST['coordination_user_ids'] ?? [])) : array_map('intval', array_column($existingCoordination, 'participant_user_id'));
            $coordinationNote = $conflict ? (string)($_POST['coordination_note'] ?? '') : (string)($existingCoordination[0]['note'] ?? '');
            require __DIR__ . '/../includes/coordination_field.php';
          ?>
        <?php endif; ?>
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
          <button type="submit" name="save_mode" value="submit" <?= $lockMessage ? 'disabled' : '' ?>><?= $conflict ? 'Save anyway (replace their version)' : ($report['status'] === 'draft' ? 'Submit Report' : 'Save Changes') ?></button>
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
