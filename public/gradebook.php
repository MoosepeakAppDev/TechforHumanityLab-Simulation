<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

$students = $pdo->query("SELECT id, full_name, email, position, role, is_suspended FROM users WHERE role = 'student' ORDER BY full_name ASC")->fetchAll();
$rows = [];
$reportStmt = $pdo->prepare('SELECT COUNT(*) AS total_reports, SUM(status = "draft") AS drafts, SUM(status = "needs_revision") AS needs_revision, SUM(status IN ("accepted", "finalized")) AS accepted_finalized, SUM(is_late = 1) AS late_reports FROM reports WHERE user_id = ? OR (user_id IS NULL AND submitted_by_name = ?)');
$rubricStmt = $pdo->prepare('SELECT AVG(score / max_score * 100) FROM report_rubric_score_items rsi JOIN reports r ON r.id = rsi.report_id WHERE r.user_id = ? OR (r.user_id IS NULL AND r.submitted_by_name = ?)');
$legacyRubricStmt = $pdo->prepare('SELECT AVG((rs.accuracy + rs.timeliness + rs.collaboration + rs.clarity + rs.evidence_use) / 5 * 20) FROM report_rubric_scores rs JOIN reports r ON r.id = rs.report_id WHERE r.user_id = ? OR (r.user_id IS NULL AND r.submitted_by_name = ?)');
$pointsStmt = $pdo->prepare('SELECT COALESCE(SUM(points), 0) FROM point_events WHERE user_id = ?');
$reflectionStmt = $pdo->prepare('SELECT COUNT(*) AS total, MAX(id) AS latest_id FROM student_reflections WHERE user_id = ? OR student_name = ?');
$noteStmt = $pdo->prepare('SELECT COUNT(*) FROM observer_notes WHERE (target_type = "student" AND target_id = ?) OR target_label = ?');
$feedbackStmt = $pdo->prepare('SELECT COUNT(*) FROM report_feedback rf JOIN reports r ON r.id = rf.report_id WHERE r.user_id = ? OR (r.user_id IS NULL AND r.submitted_by_name = ?)');

foreach ($students as $student) {
    $reportStmt->execute([(int)$student['id'], $student['full_name']]);
    $reportCounts = $reportStmt->fetch() ?: [];
    $rubricStmt->execute([(int)$student['id'], $student['full_name']]);
    $rubricAvg = $rubricStmt->fetchColumn();
    if ($rubricAvg === null || $rubricAvg === false) {
        $legacyRubricStmt->execute([(int)$student['id'], $student['full_name']]);
        $rubricAvg = $legacyRubricStmt->fetchColumn();
    }
    $pointsStmt->execute([(int)$student['id']]);
    $reflectionStmt->execute([(int)$student['id'], $student['full_name']]);
    $reflectionRow = $reflectionStmt->fetch() ?: [];
    $noteStmt->execute([(int)$student['id'], $student['full_name']]);
    $feedbackStmt->execute([(int)$student['id'], $student['full_name']]);
    $sector = positionSectorLabel($pdo, (string)$student['position']);

    $rows[] = [
        'student' => $student,
        'sector' => $sector,
        'reports' => $reportCounts,
        'rubric_avg' => $rubricAvg === null || $rubricAvg === false ? null : (float)$rubricAvg,
        'points' => (int)$pointsStmt->fetchColumn(),
        'reflections' => (int)($reflectionRow['total'] ?? 0),
        'reflection_id' => (int)($reflectionRow['latest_id'] ?? 0),
        'notes' => (int)$noteStmt->fetchColumn(),
        'feedback' => (int)$feedbackStmt->fetchColumn(),
    ];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Gradebook</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Gradebook</h1><p>Reports, rubric quality, engagement, reflections, and notes</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="card">
      <div class="panel-heading">
        <h2>Student Gradebook</h2>
        <div class="inline-actions">
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=engagement_summary')) ?>">Engagement CSV</a>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=reports')) ?>">Reports CSV</a>
        </div>
      </div>
      <div class="responsive-table gradebook-table" role="table" aria-label="Student gradebook">
        <span role="columnheader">Student</span>
        <span role="columnheader">Role / Sector</span>
        <span role="columnheader">Reports</span>
        <span role="columnheader">Rubric</span>
        <span role="columnheader">Engagement</span>
        <span role="columnheader">Reflection</span>
        <span role="columnheader">Notes</span>
        <?php foreach ($rows as $row): ?>
          <?php $student = $row['student']; $reports = $row['reports']; ?>
          <span role="cell">
            <strong><?= htmlspecialchars($student['full_name']) ?></strong><br>
            <small><?= htmlspecialchars($student['email']) ?><?= !empty($student['is_suspended']) ? ' · suspended' : '' ?></small>
          </span>
          <span role="cell"><?= htmlspecialchars($student['position']) ?><br><small><?= htmlspecialchars($row['sector']) ?></small></span>
          <span role="cell">
            <?= (int)($reports['total_reports'] ?? 0) ?> total<br>
            <small><?= (int)($reports['needs_revision'] ?? 0) ?> revision · <?= (int)($reports['accepted_finalized'] ?? 0) ?> accepted/finalized · <?= (int)($reports['late_reports'] ?? 0) ?> late</small>
          </span>
          <span role="cell"><?= $row['rubric_avg'] === null ? 'N/A' : number_format($row['rubric_avg'], 0) . '%' ?><br><small><?= (int)$row['feedback'] ?> feedback item<?= (int)$row['feedback'] === 1 ? '' : 's' ?></small></span>
          <span role="cell"><?= (int)$row['points'] ?> points</span>
          <span role="cell">
            <?php if ($row['reflection_id'] > 0): ?>
              <a class="status-badge status-accepted" href="<?= htmlspecialchars(appUrl('public/reflection_view.php?id=' . (int)$row['reflection_id'])) ?>">Read Reflection</a>
              <?php if ($row['reflections'] > 1): ?><br><small><?= (int)$row['reflections'] ?> reflections</small><?php endif; ?>
            <?php else: ?>
              <span class="status-badge status-needs_revision">Missing</span>
            <?php endif; ?>
          </span>
          <span role="cell">
            <?= (int)$row['notes'] ?> note<?= (int)$row['notes'] === 1 ? '' : 's' ?><br>
            <a href="<?= htmlspecialchars(appUrl('public/observer_notes.php?target_type=student&target_id=' . (int)$student['id'])) ?>">Observer notes</a>
          </span>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
