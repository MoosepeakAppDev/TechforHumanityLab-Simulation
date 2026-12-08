<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$targetId = (int)($_GET['user_id'] ?? $_POST['user_id'] ?? 0);
$stmt = $pdo->prepare("SELECT id, full_name, role, position, profile_image_path FROM users WHERE id = ? AND is_suspended = 0 AND role <> 'admin' LIMIT 1");
$stmt->execute([$targetId]);
$target = $stmt->fetch() ?: null;
$canTag = in_array($user['role'] ?? '', ['student', 'admin'], true) || canSubmitIncidentReports($pdo, $user);
$message = '';
$messageClass = 'success';

if (!$target || $targetId === (int)$user['id'] || !$canTag) {
    http_response_code(404);
}

if ($target && $canTag && $targetId !== (int)$user['id'] && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $reportId = (int)($_POST['report_id'] ?? 0);
    $own = $pdo->prepare("SELECT id, title FROM reports WHERE id = ? AND user_id = ? AND status <> 'finalized' LIMIT 1");
    $own->execute([$reportId, (int)$user['id']]);
    $report = $own->fetch();
    $lock = simulationWriteLockMessage($pdo, $user, 'tag');
    if (!$report) {
        $message = 'You can only tag people on your own reports that are not finalized.';
        $messageClass = 'error';
    } elseif ($lock !== null) {
        $message = $lock;
        $messageClass = 'error';
    } elseif (($_POST['action'] ?? '') === 'untag') {
        $pdo->prepare("DELETE FROM report_collaborators WHERE report_id = ? AND user_id = ? AND source = 'direct'")->execute([$reportId, $targetId]);
        $message = $target['full_name'] . ' is no longer tagged on “' . $report['title'] . '”.';
    } elseif (addDirectReportCollaborator($pdo, $reportId, $targetId, $user)) {
        creditReportContributors($pdo, $reportId);
        logActivity($pdo, 'report_collaborator_tagged', $target['full_name'] . ' tagged on ' . $report['title'], null, $user, 'public/report_view.php?id=' . $reportId);
        $message = $target['full_name'] . ' is tagged on “' . $report['title'] . '” and has been notified.';
    } else {
        $message = 'That person could not be tagged on this report.';
        $messageClass = 'error';
    }
}

$reports = [];
if ($target) {
    $stmt = $pdo->prepare("SELECT r.id, r.title, r.status, r.report_type, r.created_at, rc.source AS tag_source FROM reports r LEFT JOIN report_collaborators rc ON rc.report_id = r.id AND rc.user_id = ? WHERE r.user_id = ? AND r.status <> 'finalized' ORDER BY r.created_at DESC LIMIT 50");
    $stmt->execute([$targetId, (int)$user['id']]);
    $reports = $stmt->fetchAll();
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Tag on a Report</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Tag on a Report</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if (!$target || $targetId === (int)$user['id'] || !$canTag): ?>
      <p class="error">That person cannot be tagged.</p>
      <p><a href="<?= htmlspecialchars(appUrl('public/role_directory.php')) ?>">Back to the personnel directory</a></p>
    <?php else: ?>
      <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>" role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>
      <section class="card person-identity">
        <?= avatarHtml($target, 'lg') ?>
        <div>
          <h2><?= htmlspecialchars($target['full_name']) ?></h2>
          <p><?= htmlspecialchars(implode(' · ', userPositionNames($pdo, $target))) ?></p>
        </div>
      </section>
      <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/submit_report.php?collaborator_id=' . (int)$targetId)) ?>">Start a new report with <?= htmlspecialchars($target['full_name']) ?> tagged</a></p>
      <section class="card">
        <h2>Or tag them on one of your reports</h2>
        <?php if (!$reports): ?><p class="empty-state">You have no reports that can be edited.</p><?php endif; ?>
        <ul class="tag-report-list">
          <?php foreach ($reports as $report): ?>
            <li>
              <div>
                <strong><?= htmlspecialchars($report['title']) ?></strong>
                <small><?= htmlspecialchars(reportStatusLabel((string)$report['status'])) ?><?= $report['report_type'] === 'aar' ? ' · AAR' : '' ?></small>
              </div>
              <form method="post" data-submit-once>
                <?= csrfField() ?>
                <input type="hidden" name="user_id" value="<?= (int)$targetId ?>">
                <input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>">
                <?php if ($report['tag_source'] === 'direct'): ?>
                  <input type="hidden" name="action" value="untag">
                  <button type="submit">Remove tag</button>
                <?php elseif ($report['tag_source'] === 'position'): ?>
                  <span class="form-note">Already tagged (by role)</span>
                <?php else: ?>
                  <input type="hidden" name="action" value="tag">
                  <button type="submit">Tag <?= htmlspecialchars($target['full_name']) ?></button>
                <?php endif; ?>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>
