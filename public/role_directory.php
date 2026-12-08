<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

$stmt = $pdo->query("SELECT u.id, u.full_name, u.role, u.position, r.id AS report_id, r.title AS report_title, r.report_day, r.status AS report_status, r.report_type, d.due_day FROM users u LEFT JOIN reports r ON r.user_id = u.id AND r.status <> 'draft' LEFT JOIN submission_deadlines d ON d.id = r.deadline_id WHERE u.is_suspended = 0 ORDER BY COALESCE(NULLIF(u.position, ''), 'Unassigned role') ASC, u.full_name ASC, r.report_day ASC, r.created_at ASC");
$directory = [];
foreach ($stmt->fetchAll() as $row) {
    $position = trim((string)($row['position'] ?? '')) ?: 'Unassigned role';
    $directory[$position][$row['id']]['user'] = [
        'id' => (int)$row['id'],
        'full_name' => $row['full_name'],
        'role' => $row['role'],
    ];
    if (!empty($row['report_id'])) {
        $directory[$position][$row['id']]['reports'][] = [
            'id' => (int)$row['report_id'],
            'title' => $row['report_title'],
            'day' => (int)($row['due_day'] ?: $row['report_day'] ?: 0),
            'status' => $row['report_status'],
            'type' => $row['report_type'],
        ];
    }
}

$roleLabels = $auth->getRoles();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Simulation Roles &amp; Updates</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Simulation Roles &amp; Updates</h1><p>Participants, incident reports, and After Action Reports</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <p class="form-note">Select a participant to open their profile, send an individual message, or review their submitted incident reports and After Action Report (AAR).</p>
    <div class="role-directory-list">
      <?php foreach ($directory as $position => $participants): ?>
        <section class="dashboard-panel role-directory-group">
          <div class="panel-heading"><h2><?= htmlspecialchars($position) ?></h2><span><?= count($participants) ?> participant<?= count($participants) === 1 ? '' : 's' ?></span></div>
          <?php foreach ($participants as $participant): ?>
            <?php $participantUser = $participant['user']; ?>
            <article class="role-directory-person">
              <div>
                <h3><a href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . $participantUser['id'])) ?>"><?= htmlspecialchars($participantUser['full_name']) ?></a></h3>
                <small><?= htmlspecialchars($roleLabels[$participantUser['role']] ?? $participantUser['role']) ?></small>
              </div>
              <div class="inline-actions">
                <a class="button-link" href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . $participantUser['id'])) ?>">Profile</a>
                <a class="button-link" href="<?= htmlspecialchars(appUrl('public/messages.php?recipient_type=individual&recipient_id=' . $participantUser['id'])) ?>">Message</a>
              </div>
              <div class="role-directory-reports">
                <?php if (empty($participant['reports'])): ?><span class="empty-state">No submitted reports yet.</span><?php endif; ?>
                <?php foreach ($participant['reports'] as $report): ?>
                  <?php $isAar = $report['type'] === 'aar'; ?>
                  <a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . $report['id'])) ?>"><?= htmlspecialchars($isAar ? 'After Action Report (AAR)' : 'Day ' . $report['day'] . ' Report') ?>: <?= htmlspecialchars($report['title']) ?></a>
                <?php endforeach; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    </div>
  </main>
</body>
</html>