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
$roleLabels = $auth->getRoles();
$submitterRole = $roleLabels[$user['role']] ?? $user['role'];
$aarRequested = !empty($_GET['aar']) || !empty($_POST['aar']) || !empty($_GET['after_action_review']) || !empty($_POST['after_action_review']);
// Positions this account may report as. Someone covering two roles picks one;
// red team members may only file incident reports for an agency role they hold.
$reportablePositions = ($user['role'] ?? '') === 'red_team' ? userAgencyPositions($pdo, $user) : userPositionNames($pdo, $user);
if ($aarRequested) {
    // The AAR is a personal reflection on the whole exercise, filed once per
    // person under their main role; red team members file it too.
    $reportablePositions = array_values(array_filter([(string)($user['position'] ?? '')]));
}
$accessDenied = null;
if (($user['role'] ?? '') === 'red_team' && !$aarRequested && !$reportablePositions) {
    http_response_code(403);
    $accessDenied = 'Red team members review incident reports. You can only file an incident report for an agency or sector role you also hold. Your daily reflection and After Action Report are under Simulation in the menu.';
}
$requestedPosition = trim((string)($_POST['submitting_as'] ?? $_GET['submitting_as'] ?? ''));
$submitterPosition = in_array($requestedPosition, $reportablePositions, true) ? $requestedPosition : (string)($reportablePositions[0] ?? ($user['position'] ?? ''));
$submitterSector = $submitterPosition === '' ? 'No sector' : positionDisplaySector($pdo, $submitterPosition);
$preTaggedPositions = [];
$collaboratorId = (int)($_GET['collaborator_id'] ?? 0);
if ($collaboratorId > 0) {
    $collaboratorStmt = $pdo->prepare('SELECT position FROM users WHERE id = ? AND is_suspended = 0 LIMIT 1');
    $collaboratorStmt->execute([$collaboratorId]);
    $preTaggedPositions = array_filter([(string)$collaboratorStmt->fetchColumn()]);
}
$collaborationOptions = array_values(array_filter(simulationPositions($pdo), static function ($position) use ($submitterPosition) {
    return $position !== $submitterPosition;
}));
$deadlineOptions = activeSubmissionDeadlines($pdo);
$currentDay = getCurrentSimulationDay($pdo);
$evidenceOptions = releasedReportEvidenceOptions($pdo, $currentDay);
$selectedInjectId = (int)($_GET['inject_id'] ?? $_POST['inject_id'] ?? 0);
$statusUpdateMode = !empty($_GET['status_update']) || !empty($_POST['status_update']);
$aarMode = !empty($_GET['aar']) || !empty($_POST['aar']) || !empty($_GET['after_action_review']) || !empty($_POST['after_action_review']);
$selectedDeadlineId = (int)($_GET['deadline_id'] ?? $_POST['deadline_id'] ?? 0);
$selectedDeadline = $selectedDeadlineId > 0 ? submissionDeadlineById($pdo, $selectedDeadlineId) : null;
if ($aarMode) {
    $selectedDeadline = afterActionReportDeadline($pdo);
    $selectedDeadlineId = $selectedDeadline ? (int)$selectedDeadline['id'] : 0;
}
$panelInject = $selectedInjectId > 0 ? releasedInject($pdo, $selectedInjectId, $currentDay) : null;
$selectedInjectTitle = '';
if ($selectedInjectId > 0) {
  $injectStmt = $pdo->prepare('SELECT title FROM map_injects WHERE id = ? AND release_day <= ? AND is_cleared = 0 LIMIT 1');
  $injectStmt->execute([$selectedInjectId, $currentDay]);
  $selectedInjectTitle = (string)($injectStmt->fetchColumn() ?: '');
}
$prefilledTitle = $selectedInjectTitle;
if ($prefilledTitle === '' && $aarMode) {
  $prefilledTitle = 'After Action Report (AAR) - ' . $submitterPosition;
} elseif ($prefilledTitle === '' && $statusUpdateMode && $selectedDeadline) {
    $prefilledTitle = 'Day ' . (int)$selectedDeadline['due_day'] . ' Status Update - ' . $submitterPosition;
}

$message = $accessDenied ?? '';
$autosaveKey = 'report:new:' . ($aarMode ? 'aar' : ($statusUpdateMode ? 'status' : 'incident')) . ':' . ($aarMode ? 0 : $selectedInjectId);
$duplicateWarning = null;
$submissionToken = newSubmissionToken();
$postedTitle = null;
$postedBody = null;
$coordinationSelected = [];
$coordinationNote = '';
$lockMessage = simulationWriteLockMessage($pdo, $user, 'submit_report');
if ($aarMode && $user['role'] !== 'admin' && $currentDay !== 5) {
    http_response_code(403);
    $lockMessage = 'The After Action Report (AAR) is available on simulation Day 5.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $accessDenied === null) {
    verifyCsrfToken();
    $title = trim($_POST['title'] ?? '');
    $body = trim($_POST['body'] ?? '');
    $postedTitle = $title;
    $postedBody = $body;
    $coordinationSelected = array_map('intval', (array)($_POST['coordination_user_ids'] ?? []));
    $coordinationNote = trim((string)($_POST['coordination_note'] ?? ''));
    $collaboratedRoles = array_values(array_filter(array_map('trim', (array)($_POST['collaborated_roles'] ?? [])), static function ($role) use ($pdo) {
        return in_array($role, simulationPositions($pdo), true);
    }));
    $collaboratedRolesText = implode('; ', array_unique($collaboratedRoles));
    $deadlineId = (int)($_POST['deadline_id'] ?? 0);
    $deadline = $aarMode ? $selectedDeadline : submissionDeadlineById($pdo, $deadlineId);
    $deadlineLabel = $deadline ? deadlineDisplayLabel($deadline) : null;
    $isLate = isSubmissionLate($pdo, $deadline) ? 1 : 0;
    $saveMode = $_POST['save_mode'] ?? 'submit';
    $status = $saveMode === 'draft' ? 'draft' : 'submitted';
    $platformFeedback = trim($_POST['platform_feedback'] ?? '');
    $linkedNewsIds = (array)($_POST['linked_news_ids'] ?? []);
    $linkedInjectIds = (array)($_POST['linked_inject_ids'] ?? []);

    $submissionToken = validSubmissionToken($_POST['submission_token'] ?? '') ?? newSubmissionToken();
    $reportType = $aarMode ? 'aar' : 'incident';
    $existingByToken = reportBySubmissionToken($pdo, $submissionToken);
    if ($existingByToken && (int)$existingByToken['user_id'] !== (int)$user['id']) {
        // Tokens are random per form render; a foreign match means a forged or
        // reused token. Never touch someone else's report.
        $existingByToken = null;
        $submissionToken = newSubmissionToken();
    }

    if ($lockMessage !== null) {
        $message = $lockMessage;
    } elseif ($title === '' || $body === '') {
        $message = 'Please provide both a title and a report body.';
    } elseif ($existingByToken && $existingByToken['status'] !== 'draft') {
        // Same form posted twice (double click, network retry, back + resubmit).
        clearAutosaveDraft($pdo, (int)$user['id'], $autosaveKey);
        header('Location: ' . appUrl('public/my_reports.php?submitted=1&duplicate=1&report_id=' . (int)$existingByToken['id'] . '#report-' . (int)$existingByToken['id']));
        exit;
    } elseif ($status === 'submitted' && !$existingByToken && ($identical = recentIdenticalReport($pdo, (int)$user['id'], $title, $body, $reportType))) {
        clearAutosaveDraft($pdo, (int)$user['id'], $autosaveKey);
        header('Location: ' . appUrl('public/my_reports.php?submitted=1&duplicate=1&report_id=' . (int)$identical['id'] . '#report-' . (int)$identical['id']));
        exit;
    } elseif ($status === 'submitted' && !$aarMode && empty($_POST['confirm_duplicate']) && ($collaboratorReport = existingIncidentReportForUser($pdo, $user, $linkedInjectIds, (int)($existingByToken['id'] ?? 0)))) {
        $duplicateWarning = $collaboratorReport;
        $message = 'A report for this incident that you wrote or are tagged on has already been submitted. Open it to add your input, or confirm below that you want to file a separate report.';
    } else {
        $reportId = 0;
        if ($existingByToken) {
            // A draft saved from this same form: update it instead of inserting another row.
            $reportId = (int)$existingByToken['id'];
            saveReportVersion($pdo, $reportId, $user);
            $stmt = $pdo->prepare('UPDATE reports SET title = ?, body = ?, status = ?, collaborated_roles = ?, deadline_id = ?, deadline_label = ?, report_day = ?, is_late = ?, platform_feedback = ?, updated_at = NOW() WHERE id = ? AND status = \'draft\'');
            $stmt->execute([$title, $body, $status, $collaboratedRolesText, $deadline ? (int)$deadline['id'] : null, $deadlineLabel, $currentDay, $isLate, $platformFeedback ?: null, $reportId]);
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO reports (title, body, status, user_id, submitted_by_name, collaborated_roles, submitter_role, submitter_position, submitter_sector, deadline_id, deadline_label, report_day, is_late, platform_feedback, report_type, submission_token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$title, $body, $status, $user['id'], $user['full_name'], $collaboratedRolesText, $submitterRole, $submitterPosition, $submitterSector, $deadline ? (int)$deadline['id'] : null, $deadlineLabel, $currentDay, $isLate, $platformFeedback ?: null, $reportType, $submissionToken]);
                $reportId = (int)$pdo->lastInsertId();
            } catch (PDOException $e) {
                // Two simultaneous posts of the same form: the unique token index
                // lets exactly one insert win; return that report to the other.
                $winner = $e->getCode() === '23000' ? reportBySubmissionToken($pdo, $submissionToken) : null;
                if (!$winner) {
                    throw $e;
                }
                clearAutosaveDraft($pdo, (int)$user['id'], $autosaveKey);
        header('Location: ' . appUrl('public/my_reports.php?submitted=1&duplicate=1&report_id=' . (int)$winner['id'] . '#report-' . (int)$winner['id']));
                exit;
            }
        }
        syncReportEvidenceLinks($pdo, $reportId, $linkedNewsIds, $linkedInjectIds);
        syncReportCollaborators($pdo, $reportId, $user);
        if (!$aarMode) {
            saveReportCoordination($pdo, $reportId, $user, $coordinationSelected, $coordinationNote);
        }
        creditReportContributors($pdo, $reportId);
        if ($status === 'submitted') {
            awardPoint($pdo, $user, 'report_submitted', $reportId);
            logActivity($pdo, 'report_submitted', 'Report submitted' . ($isLate ? ' late' : '') . ': ' . $title, $body, $user, 'public/reports.php');
            notifyRoles($pdo, ['admin', 'red_team'], 'New report submitted', $title . ' was submitted by ' . $user['full_name'] . ($isLate ? ' and marked late.' : '.'), 'public/red_team_queue.php', $user['id']);
            raiseInstructorAlert($pdo, 'report_submitted:' . $reportId, 'report_submitted', 'Report submitted', $title . ' was submitted by ' . $user['full_name'] . ($isLate ? ' and marked late.' : '.'), $isLate ? 'warning' : 'info', 'public/red_team_queue.php');
            clearAutosaveDraft($pdo, (int)$user['id'], $autosaveKey);
        header('Location: ' . appUrl('public/my_reports.php?submitted=1&report_id=' . $reportId . '#report-' . $reportId));
            exit;
        } else {
            logActivity($pdo, 'report_drafted', 'Report draft saved: ' . $title, null, $user, 'public/my_reports.php');
            clearAutosaveDraft($pdo, (int)$user['id'], $autosaveKey);
            $message = 'Draft saved. You can submit it from My Reports when it is ready.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $aarMode ? 'After Action Report (AAR)' : 'Submit Report' ?></title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1><?= $aarMode ? 'After Action Report (AAR)' : 'Submit Report' ?></h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php endif; ?>
    <?php if ($message && $message !== $lockMessage): ?><p class="<?= strpos($message, 'Report submitted successfully') === 0 || strpos($message, 'Draft saved') === 0 ? 'success' : 'error' ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <?php if ($accessDenied): ?><p class="error" role="alert"><?= htmlspecialchars($accessDenied) ?></p><?php endif; ?>
    <?php if (!$accessDenied && (!$aarMode || !$lockMessage)): ?>
    <?php if ($duplicateWarning): ?>
      <section class="notice-panel" role="alert">
        <h2>This incident already has a report</h2>
        <p><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$duplicateWarning['id'])) ?>"><?= htmlspecialchars($duplicateWarning['title']) ?></a> by <?= htmlspecialchars((string)$duplicateWarning['submitted_by_name']) ?> (<?= htmlspecialchars(reportStatusLabel((string)$duplicateWarning['status'])) ?>).</p>
        <p>To submit a separate report anyway, tick “Submit as a separate report” below and submit again. Your text is still in the form.</p>
      </section>
    <?php endif; ?>
    <div class="report-workspace">
    <div class="report-side">
      <?= $panelInject ? incidentPanelHtml($pdo, $panelInject) : '' ?>
      <?= savedNotesPanelHtml($pdo, $user, 'report-body') ?>
    </div>
    <form method="post" class="card" data-submit-once<?= $lockMessage ? '' : autosaveFormAttributes($pdo, $user, $autosaveKey) ?>>
      <?= csrfField() ?>
      <input type="hidden" name="submission_token" value="<?= htmlspecialchars($submissionToken) ?>">
      <?php if ($selectedInjectId > 0): ?><input type="hidden" name="inject_id" value="<?= (int)$selectedInjectId ?>"><?php endif; ?>
      <?php if ($aarMode): ?><input type="hidden" name="aar" value="1"><?php endif; ?>
      <label>Title</label>
      <input type="text" name="title" value="<?= htmlspecialchars($postedTitle ?? $prefilledTitle) ?>" required>
      <section class="report-guidance" aria-labelledby="report-guidance-title">
        <h2 id="report-guidance-title">What to include</h2>
        <?php if ($aarMode): ?>
          <ul>
            <?php foreach (afterActionReportQuestions(($user['role'] ?? '') === 'red_team') as $question): ?><li><?= htmlspecialchars($question) ?></li><?php endforeach; ?>
          </ul>
        <?php elseif ($statusUpdateMode): ?>
          <p>Provide an update on what you have accomplished today in your role as <?= htmlspecialchars($submitterPosition) ?>.</p>
          <p>Include decisions made, actions completed, coordination with other actors, resources or communications handled, unresolved issues, and your next steps.</p>
        <?php else: ?>
          <p>Describe the incident, the evidence you used, the decisions or recommendations being made, and the expected next steps.</p>
        <?php endif; ?>
        <?php if (!$aarMode): ?><p><strong>Actor responses:</strong> Explain how each relevant actor, agency, organization, or partner should respond, including responsibilities, coordination, resources, and communications.</p><?php endif; ?>
      </section>
      <label class="report-body-label">Report body</label>
      <textarea id="report-body" name="body" rows="12" required data-format-toolbar aria-describedby="format-help"><?= htmlspecialchars((string)$postedBody) ?></textarea>
      <p id="format-help" class="form-note">Formatting: **bold**, _italic_, “## ” heading, “- ” bullet, “1. ” numbered item. Shortcuts: Ctrl/⌘+B, Ctrl/⌘+I.</p>
      <?php if ($aarMode): ?>
        <input type="hidden" name="deadline_id" value="<?= (int)$selectedDeadlineId ?>">
        <p class="form-note">Due: <?= htmlspecialchars($selectedDeadline ? deadlineDisplayLabel($selectedDeadline) : 'Day 5') ?></p>
      <?php else: ?>
      <label>Submission deadline</label>
      <select name="deadline_id">
        <option value="">No deadline window</option>
        <?php foreach ($deadlineOptions as $deadline): ?>
          <option value="<?= (int)$deadline['id'] ?>" <?= $selectedDeadlineId === (int)$deadline['id'] ? 'selected' : '' ?>><?= htmlspecialchars(deadlineDisplayLabel($deadline)) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="form-note">Current simulation day: Day <?= (int)$currentDay ?>. Reports are marked late when submitted after the selected deadline window.</p>
      <?php endif; ?>
      <label>Collaborating roles<?= $aarMode ? ' (optional)' : '' ?></label>
      <p class="form-note">Select any simulation roles you worked with while preparing this report.</p>
      <?= collaboratorPickerHtml($collaborationOptions, $collaboratedRoles ?? $preTaggedPositions, positionHolderNames($pdo)) ?>
      <?php if (!$aarMode) { require __DIR__ . '/../includes/coordination_field.php'; } ?>
      <?php if (count($reportablePositions) > 1): ?>
        <label for="submitting-as">Submitting as</label>
        <select id="submitting-as" name="submitting_as">
          <?php foreach ($reportablePositions as $position): ?>
            <option value="<?= htmlspecialchars($position) ?>" <?= $position === $submitterPosition ? 'selected' : '' ?>><?= htmlspecialchars($position) ?> (<?= htmlspecialchars(positionSectorLabel($pdo, $position)) ?>)</option>
          <?php endforeach; ?>
        </select>
        <p class="form-note">You hold more than one simulation role. Choose the role this report is filed under.</p>
      <?php endif; ?>
      <p class="form-note">Submission metadata: <?= htmlspecialchars($submitterRole) ?> · <?= htmlspecialchars($submitterPosition) ?> · <?= htmlspecialchars($submitterSector) ?></p>
      <h3>Linked Evidence</h3>
      <p class="form-note">Select the released news articles and map incidents this report responds to or uses as evidence.</p>
      <div class="evidence-picker-grid">
        <section>
          <h4>News Articles</h4>
          <?php if (!$evidenceOptions['news']): ?><p class="empty-state">No news articles have been released yet.</p><?php endif; ?>
          <?php foreach ($evidenceOptions['news'] as $item): ?>
            <label class="checkbox-row reset-option">
              <input type="checkbox" name="linked_news_ids[]" value="<?= (int)$item['id'] ?>" <?= in_array((string)$item['id'], array_map('strval', $linkedNewsIds ?? []), true) ? 'checked' : '' ?>>
              <span>Day <?= (int)$item['release_day'] ?> · <?= htmlspecialchars($item['headline']) ?><?= !empty($item['source_date']) ? ' · ' . htmlspecialchars($item['source_date']) : '' ?></span>
            </label>
          <?php endforeach; ?>
        </section>
        <section>
          <h4>Map Incidents</h4>
          <?php if (!$evidenceOptions['injects']): ?><p class="empty-state">No map incidents have been released yet.</p><?php endif; ?>
          <?php foreach ($evidenceOptions['injects'] as $item): ?>
            <label class="checkbox-row reset-option">
              <input type="checkbox" name="linked_inject_ids[]" value="<?= (int)$item['id'] ?>" <?= $selectedInjectId === (int)$item['id'] || in_array((string)$item['id'], array_map('strval', $linkedInjectIds ?? []), true) ? 'checked' : '' ?>>
              <span>Day <?= (int)$item['release_day'] ?> · <?= htmlspecialchars($item['title']) ?> · <?= htmlspecialchars($item['location']) ?></span>
            </label>
          <?php endforeach; ?>
        </section>
      </div>
      <?php if ($duplicateWarning): ?>
        <label class="checkbox-row"><input type="checkbox" name="confirm_duplicate" value="1"> Submit as a separate report</label>
      <?php endif; ?>
      <div class="inline-actions">
        <button type="submit" name="save_mode" value="submit" <?= $lockMessage ? 'disabled' : '' ?>>Submit Report</button>
        <button type="submit" name="save_mode" value="draft" <?= $lockMessage ? 'disabled' : '' ?>>Save Draft</button>
      </div>
    </form>
    </div>
    <?php endif; ?>
  </main>
</body>
</html>
