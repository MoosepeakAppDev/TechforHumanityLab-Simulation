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
$rubricCriteria = activeRubricCriteria($pdo);
$message = '';
$messageClass = 'success';

function queueFilterValue(string $key, string $default = ''): string {
    return trim((string)($_GET[$key] ?? $default));
}

function quickPresetScores(string $preset): array {
    if ($preset === 'strong') {
        return ['accuracy' => 5, 'timeliness' => 5, 'collaboration' => 4, 'clarity' => 5, 'evidence_use' => 5];
    }
    if ($preset === 'developing') {
        return ['accuracy' => 3, 'timeliness' => 3, 'collaboration' => 3, 'clarity' => 3, 'evidence_use' => 3];
    }
    if ($preset === 'revision') {
        return ['accuracy' => 2, 'timeliness' => 2, 'collaboration' => 2, 'clarity' => 2, 'evidence_use' => 2];
    }

    return ['accuracy' => 4, 'timeliness' => 4, 'collaboration' => 4, 'clarity' => 4, 'evidence_use' => 4];
}

function queueExcerpt(string $text, int $limit = 220): string {
    $text = trim($text);
    if (strlen($text) <= $limit) {
        return $text;
    }

    return rtrim(substr($text, 0, $limit - 3)) . '...';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'bulk_assign') {
        $reportIds = array_values(array_filter(array_map('intval', (array)($_POST['report_ids'] ?? []))));
        $reviewerId = (int)($_POST['reviewer_id'] ?? 0);
        $reviewerStmt = $pdo->prepare('SELECT id, full_name, role FROM users WHERE id = ? AND role IN ("admin", "red_team") AND is_suspended = 0 LIMIT 1');
        $reviewerStmt->execute([$reviewerId]);
        $reviewer = $reviewerStmt->fetch() ?: [];
        $reviewerName = (string)($reviewer['full_name'] ?? '');
        // Never assign a report to a reviewer who may not review it (own work, red team AARs).
        $skipped = 0;
        if ($reviewer) {
            $reportIds = array_values(array_filter($reportIds, static function ($reportId) use ($pdo, $reviewer, &$skipped) {
                $ok = canReviewReport($reviewer, reviewContextForReport($pdo, (int)$reportId));
                $skipped += $ok ? 0 : 1;
                return $ok;
            }));
        }
        if ($reviewerName !== '' && !$reportIds && $skipped > 0) {
            $message = $reviewerName . ' cannot review the selected report' . ($skipped === 1 ? '' : 's') . ' (their own work, or a red team AAR, which instructors review).';
            $messageClass = 'error';
        } elseif (!$reportIds || $reviewerName === '') {
            $message = 'Choose at least one report and a reviewer.';
            $messageClass = 'error';
        } else {
            $update = $pdo->prepare('UPDATE reports SET assigned_reviewer_id = ?, assigned_reviewer_name = ? WHERE id = ?');
            foreach ($reportIds as $reportId) {
                $update->execute([$reviewerId, $reviewerName, $reportId]);
            }
            logActivity($pdo, 'report_reviewed', count($reportIds) . ' report' . (count($reportIds) === 1 ? '' : 's') . ' assigned to ' . $reviewerName, null, $user, 'public/red_team_queue.php');
            $message = 'Reviewer assignment saved.' . ($skipped > 0 ? ' ' . $skipped . ' report' . ($skipped === 1 ? ' was' : 's were') . ' skipped because ' . $reviewerName . ' cannot review ' . ($skipped === 1 ? 'it' : 'them') . ' (own work, or a red team AAR, which instructors review).' : '');
        }
    } elseif ($action === 'quick_review') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $status = (string)($_POST['status'] ?? 'under_review');
        $feedback = trim((string)($_POST['feedback'] ?? ''));
        $preset = (string)($_POST['preset'] ?? 'solid');
        if ($reportId <= 0 || !array_key_exists($status, reportStatuses())) {
            $message = 'Choose a valid report and status.';
            $messageClass = 'error';
        } else {
            $reportStmt = $pdo->prepare('SELECT r.title, r.status, r.user_id, r.report_type, u.role AS author_role FROM reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ? LIMIT 1');
            $reportStmt->execute([$reportId]);
            $reportRow = $reportStmt->fetch() ?: [];
            $reportTitle = (string)($reportRow['title'] ?? '');
            $previousStatus = (string)($reportRow['status'] ?? '');
            if ($reportTitle === '') {
                $message = 'Report not found.';
                $messageClass = 'error';
            } elseif (($refusal = reviewRefusalReason($user, $reportRow)) !== null) {
                $message = $refusal;
                $messageClass = 'error';
            } else {
                $update = $pdo->prepare('UPDATE reports SET status = ?, assigned_reviewer_id = ?, assigned_reviewer_name = ? WHERE id = ?');
                $update->execute([$status, (int)$user['id'], $user['full_name'], $reportId]);
                if (in_array($status, ['accepted', 'finalized'], true)) {
                  generateMapIntensityKml($pdo);
                }
                if ($feedback !== '') {
                    $feedbackStmt = $pdo->prepare('INSERT INTO report_feedback (report_id, reviewer_name, feedback) VALUES (?, ?, ?)');
                    $feedbackStmt->execute([$reportId, $user['full_name'], $feedback]);
                }

                $scores = quickPresetScores($preset);
                $rubricStmt = $pdo->prepare('INSERT INTO report_rubric_scores (report_id, reviewer_id, reviewer_name, accuracy, timeliness, collaboration, clarity, evidence_use, comments) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $rubricStmt->execute([$reportId, (int)$user['id'], $user['full_name'], $scores['accuracy'], $scores['timeliness'], $scores['collaboration'], $scores['clarity'], $scores['evidence_use'], $feedback ?: null]);
                if ($rubricCriteria) {
                    $itemStmt = $pdo->prepare('INSERT INTO report_rubric_score_items (report_id, reviewer_id, reviewer_name, criterion_id, criterion_label, score, max_score, weight, comments) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $presetAverage = array_sum($scores) / count($scores);
                    foreach ($rubricCriteria as $criterion) {
                        $maxScore = max(1, (int)$criterion['max_score']);
                        $score = min($maxScore, max(0, round($presetAverage / 5 * $maxScore, 1)));
                        $itemStmt->execute([$reportId, (int)$user['id'], $user['full_name'], (int)$criterion['id'], $criterion['label'], $score, $maxScore, (float)$criterion['weight'], $feedback ?: null]);
                    }
                }

                if ($status !== $previousStatus || $feedback !== '') {
                    notifyReportStatusChange($pdo, $reportId, $status, $reportTitle, $feedback);
                }
                if ($status === 'needs_revision') {
                    raiseInstructorAlert($pdo, 'revision_requested:' . $reportId . ':' . date('YmdHis'), 'revision_requested', 'Red team requested revision', $reportTitle . ' was returned for revision.', 'warning', 'public/red_team_queue.php');
                }
                logActivity($pdo, 'report_feedback', 'Quick review saved: ' . $reportTitle, $feedback ?: reportStatusLabel($status), $user, 'public/red_team_queue.php');
                $message = 'Quick review saved.';
            }
        }
    }
}

$statusFilter = queueFilterValue('status', 'open');
$sectorFilter = queueFilterValue('sector', 'all');
$dayFilter = queueFilterValue('day', 'all');
$assignedFilter = queueFilterValue('assigned', 'all');
$where = [];
$params = [];

if ($statusFilter === 'open') {
    $where[] = "reports.status IN ('submitted', 'under_review', 'needs_revision')";
} elseif (array_key_exists($statusFilter, reportStatuses())) {
    $where[] = 'reports.status = ?';
    $params[] = $statusFilter;
}
if ($sectorFilter !== 'all' && in_array($sectorFilter, array_values(sectorLabels()), true)) {
    $where[] = 'reports.submitter_sector = ?';
    $params[] = $sectorFilter;
}
if ($dayFilter !== 'all') {
    $where[] = 'reports.report_day = ?';
    $params[] = max(1, min(5, (int)$dayFilter));
}
if ($assignedFilter === 'mine') {
    $where[] = 'reports.assigned_reviewer_id = ?';
    $params[] = (int)$user['id'];
} elseif ($assignedFilter === 'unassigned') {
    $where[] = 'reports.assigned_reviewer_id IS NULL';
}

$sql = 'SELECT reports.*, users.role AS author_role, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name FROM reports LEFT JOIN users ON users.id = reports.user_id';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY CASE reports.status WHEN 'submitted' THEN 1 WHEN 'under_review' THEN 2 WHEN 'needs_revision' THEN 3 WHEN 'draft' THEN 4 ELSE 5 END, reports.report_day ASC, reports.created_at ASC LIMIT 50";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$reports = $stmt->fetchAll();
$reviewers = $pdo->query('SELECT id, full_name, role FROM users WHERE role IN ("admin", "red_team") AND is_suspended = 0 ORDER BY role DESC, full_name ASC')->fetchAll();
$nextReport = array_values(array_filter($reports, static fn($report) => canReviewReport($user, $report)))[0] ?? null;
$templates = [
    'Please revise with clearer evidence from the news articles and map incidents.',
    'Please clarify which roles collaborated and how the recommendation was reached.',
    'Please add a more specific timeline and identify the operational consequence.',
    'Strong work. Evidence, clarity, and coordination are sufficient for acceptance.',
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Red Team Review Queue</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Red Team Review Queue</h1><p>Filters, assignments, and quick rubric actions</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>

    <form method="get" class="card queue-filter-bar">
      <label>Status
        <select name="status">
          <option value="open" <?= $statusFilter === 'open' ? 'selected' : '' ?>>Open Review Work</option>
          <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
          <?php foreach (reportStatuses() as $value => $label): ?>
            <option value="<?= htmlspecialchars($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Sector
        <select name="sector">
          <option value="all" <?= $sectorFilter === 'all' ? 'selected' : '' ?>>All Sectors</option>
          <?php foreach (sectorLabels() as $label): ?>
            <option value="<?= htmlspecialchars($label) ?>" <?= $sectorFilter === $label ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Day
        <select name="day">
          <option value="all" <?= $dayFilter === 'all' ? 'selected' : '' ?>>All Days</option>
          <?php for ($day = 1; $day <= 5; $day++): ?>
            <option value="<?= $day ?>" <?= $dayFilter === (string)$day ? 'selected' : '' ?>>Day <?= $day ?></option>
          <?php endfor; ?>
        </select>
      </label>
      <label>Assignment
        <select name="assigned">
          <option value="all" <?= $assignedFilter === 'all' ? 'selected' : '' ?>>Anyone</option>
          <option value="mine" <?= $assignedFilter === 'mine' ? 'selected' : '' ?>>Assigned To Me</option>
          <option value="unassigned" <?= $assignedFilter === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
        </select>
      </label>
      <button type="submit">Filter Queue</button>
      <?php if ($nextReport): ?><a class="button-link" href="<?= htmlspecialchars(appUrl('public/report_feedback.php?report_id=' . (int)$nextReport['id'])) ?>">Next Report</a><?php endif; ?>
    </form>

    <form method="post" id="bulk-assign-form" class="card">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="bulk_assign">
      <div class="panel-heading">
        <h2>Bulk Assign Reviewers</h2>
        <label>Reviewer
          <select name="reviewer_id">
            <option value="">Choose reviewer</option>
            <?php foreach ($reviewers as $reviewer): ?>
              <option value="<?= (int)$reviewer['id'] ?>"><?= htmlspecialchars($reviewer['full_name']) ?> · <?= htmlspecialchars($reviewer['role'] === 'admin' ? 'Admin' : 'Red Team') ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <?php if ($reports): ?><button type="submit">Assign Selected Reports</button><?php endif; ?>
    </form>

    <section class="review-queue-list">
      <?php if (!$reports): ?><p class="empty-state">No reports match these filters.</p><?php endif; ?>
      <?php foreach ($reports as $report): ?>
        <article class="card queue-report-card">
          <label class="checkbox-row">
            <input form="bulk-assign-form" type="checkbox" name="report_ids[]" value="<?= (int)$report['id'] ?>">
            <span><?= htmlspecialchars($report['title']) ?></span>
          </label>
          <div class="panel-heading">
            <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel((string)$report['status'])) ?></span>
            <small>Day <?= $report['report_day'] ? (int)$report['report_day'] : 'N/A' ?> · <?= htmlspecialchars($report['submitter_sector'] ?: 'No sector') ?></small>
          </div>
          <p><?= htmlspecialchars(queueExcerpt(plainReportText((string)$report['body']))) ?></p>
          <small>Submitted by <?= htmlspecialchars($report['submitter_name'] ?: 'Unknown') ?><?= !empty($report['assigned_reviewer_name']) ? ' · assigned to ' . htmlspecialchars($report['assigned_reviewer_name']) : ' · unassigned' ?></small>
          <?= reportEvidenceHtml($pdo, (int)$report['id']) ?>
          <?= reportLifecycleHtml((string)$report['status']) ?>

          <?php if (($cardRefusal = reviewRefusalReason($user, $report)) !== null): ?>
          <p class="form-note"><?= htmlspecialchars($cardRefusal) ?></p>
          <?php else: ?>
          <form method="post" class="quick-review-form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="quick_review">
            <input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>">
            <div class="edit-grid">
              <label>Status
                <select name="status">
                  <?php foreach (['under_review', 'needs_revision', 'accepted', 'rejected', 'finalized'] as $status): ?>
                    <option value="<?= htmlspecialchars($status) ?>" <?= $status === 'under_review' ? 'selected' : '' ?>><?= htmlspecialchars(reportStatusLabel($status)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Rubric preset
                <select name="preset">
                  <option value="solid">Solid 4/5</option>
                  <option value="strong">Strong 5/5</option>
                  <option value="developing">Developing 3/5</option>
                  <option value="revision">Revision 2/5</option>
                </select>
              </label>
              <label>Revision template
                <select class="template-select">
                  <option value="">No template</option>
                  <?php foreach ($templates as $template): ?>
                    <option value="<?= htmlspecialchars($template) ?>"><?= htmlspecialchars(queueExcerpt($template, 54)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
            </div>
            <label>Feedback</label>
            <textarea name="feedback" rows="3"></textarea>
            <div class="inline-actions">
              <button type="submit">Save Quick Review</button>
              <a class="button-link" href="<?= htmlspecialchars(appUrl('public/report_feedback.php?report_id=' . (int)$report['id'])) ?>">Detailed Review</a>
            </div>
          </form>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </section>
  </main>
  <script>
    document.querySelectorAll('.template-select').forEach(select => {
      select.addEventListener('change', () => {
        const form = select.closest('.quick-review-form');
        const textarea = form ? form.querySelector('textarea[name="feedback"]') : null;
        const status = form ? form.querySelector('select[name="status"]') : null;
        if (textarea && select.value) {
          textarea.value = select.value;
        }
        if (status && select.value && select.value.toLowerCase().includes('revise')) {
          status.value = 'needs_revision';
        }
      });
    });
  </script>
</body>
</html>
