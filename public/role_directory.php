<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$roleLabels = $auth->getRoles();

$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'sector' => (string)($_GET['sector'] ?? ''),
    'presence' => in_array($_GET['presence'] ?? '', ['active', 'today'], true) ? (string)$_GET['presence'] : '',
    'filled' => !empty($_GET['filled']),
];
$fullDirectory = personnelDirectory($pdo);
$directory = filterPersonnelDirectory($fullDirectory, $filters);
$sectors = array_values(array_unique(array_column($fullDirectory, 'sector')));
sort($sectors);
// Role counts cover simulation roles only, not the Instructors group.
$roleEntries = array_filter($fullDirectory, static fn($entry) => empty($entry['staff']));
$filledCount = count(array_filter($roleEntries, static fn($entry) => !$entry['vacant']));
$presentIds = [];
foreach ($roleEntries as $entry) {
    foreach ($entry['occupants'] as $occupant) {
        if ($occupant['presence'] !== 'away') {
            $presentIds[(int)$occupant['id']] = true;
        }
    }
}

// Submitted reports per person, for the "Reports" disclosure.
$reportsByUser = [];
$reportStmt = $pdo->query("SELECT r.id, r.user_id, r.title, r.report_type, r.report_day, d.due_day FROM reports r LEFT JOIN submission_deadlines d ON d.id = r.deadline_id WHERE r.status <> 'draft' AND r.user_id IS NOT NULL ORDER BY r.report_day ASC, r.created_at ASC");
foreach ($reportStmt->fetchAll() as $report) {
    $reportsByUser[(int)$report['user_id']][] = $report;
}
$canTag = in_array($user['role'] ?? '', ['student', 'admin'], true) || canSubmitIncidentReports($pdo, $user);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Personnel Directory</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Personnel Directory</h1><p>Who holds each role, who is here today, and how to reach them</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="metric-strip directory-metrics" aria-label="Directory summary">
      <article><span>Roles</span><strong><?= count($roleEntries) ?></strong></article>
      <article><span>Filled</span><strong><?= $filledCount ?></strong></article>
      <article><span>Vacant</span><strong><?= count($roleEntries) - $filledCount ?></strong></article>
      <article><span>Participants present today</span><strong><?= count($presentIds) ?></strong></article>
    </section>

    <form method="get" class="card directory-filters" role="search" aria-label="Filter the directory">
      <div>
        <label for="directory-q">Search name, role or sector</label>
        <input id="directory-q" type="search" name="q" value="<?= htmlspecialchars($filters['q']) ?>" placeholder="e.g. Mayor, FEMA, Jordan">
      </div>
      <div>
        <label for="directory-sector">Sector</label>
        <select id="directory-sector" name="sector">
          <option value="">All sectors</option>
          <?php foreach ($sectors as $sector): ?>
            <option value="<?= htmlspecialchars($sector) ?>" <?= $filters['sector'] === $sector ? 'selected' : '' ?>><?= htmlspecialchars($sector) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label for="directory-presence">Presence</label>
        <select id="directory-presence" name="presence">
          <option value="">Everyone</option>
          <option value="today" <?= $filters['presence'] === 'today' ? 'selected' : '' ?>>Present today</option>
          <option value="active" <?= $filters['presence'] === 'active' ? 'selected' : '' ?>>Active in the last <?= (int)PRESENCE_ACTIVE_MINUTES ?> minutes</option>
        </select>
      </div>
      <label class="checkbox-row"><input type="checkbox" name="filled" value="1" <?= $filters['filled'] ? 'checked' : '' ?>> <span>Show only filled roles</span></label>
      <div class="inline-actions">
        <button type="submit">Apply</button>
        <?php if ($filters['q'] !== '' || $filters['sector'] !== '' || $filters['presence'] !== '' || $filters['filled']): ?><a href="<?= htmlspecialchars(appUrl('public/role_directory.php')) ?>">Clear filters</a><?php endif; ?>
      </div>
    </form>

    <?php $shownRoles = count(array_filter($directory, static fn($entry) => empty($entry['staff']))); ?>
    <p class="form-note" role="status"><?= $shownRoles ?> role<?= $shownRoles === 1 ? '' : 's' ?> shown<?= count($directory) > $shownRoles ? ', plus instructors' : '' ?>.</p>
    <div class="role-directory-list">
      <?php if (!$directory): ?><p class="empty-state">No roles match these filters.</p><?php endif; ?>
      <?php foreach ($directory as $entry): ?>
        <section class="dashboard-panel role-directory-group <?= $entry['vacant'] ? 'is-vacant' : '' ?>" aria-labelledby="role-<?= md5($entry['position']) ?>">
          <div class="panel-heading">
            <h2 id="role-<?= md5($entry['position']) ?>"><?= htmlspecialchars($entry['position']) ?></h2>
            <span class="sector-tag"><?= htmlspecialchars($entry['sector']) ?></span>
            <?php if ($entry['vacant']): ?><span class="vacant-flag">Vacant role</span><?php endif; ?>
          </div>
          <?php foreach ($entry['occupants'] as $person): ?>
            <article class="role-directory-person">
              <div class="person-identity">
                <?= avatarHtml($person, 'md') ?>
                <div>
                  <h3><a href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . (int)$person['id'])) ?>"><?= htmlspecialchars($person['full_name']) ?></a></h3>
                  <small><?= $person['holding'] === 'staff' ? 'Instructor' : htmlspecialchars($roleLabels[$person['role']] ?? $person['role']) ?><?= $person['holding'] === 'additional' ? ' · also holds this role' : '' ?></small>
                  <span class="presence presence-<?= htmlspecialchars($person['presence']) ?>"><span aria-hidden="true">●</span> <?= htmlspecialchars(presenceLabel($person['presence'])) ?></span>
                </div>
              </div>
              <?php if ((int)$person['id'] !== (int)$user['id']): ?>
                <div class="inline-actions">
                  <a class="button-link" href="<?= htmlspecialchars(appUrl('public/messages.php?recipient_type=individual&recipient_id=' . (int)$person['id'])) ?>" aria-label="Message <?= htmlspecialchars($person['full_name']) ?>">Message</a>
                  <?php if ($canTag && $person['holding'] !== 'staff'): ?><a class="button-link" href="<?= htmlspecialchars(appUrl('public/tag_collaborator.php?user_id=' . (int)$person['id'])) ?>" aria-label="Tag <?= htmlspecialchars($person['full_name']) ?> on a report">Tag on report</a><?php endif; ?>
                </div>
              <?php else: ?>
                <span class="form-note">This is you.</span>
              <?php endif; ?>
              <?php $personReports = $reportsByUser[(int)$person['id']] ?? []; ?>
              <?php if ($personReports): ?>
                <details class="role-directory-reports">
                  <summary>Submitted reports (<?= count($personReports) ?>)</summary>
                  <?php foreach ($personReports as $report): ?>
                    <a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$report['id'])) ?>"><?= htmlspecialchars($report['report_type'] === 'aar' ? 'After Action Report (AAR)' : 'Day ' . (int)($report['due_day'] ?: $report['report_day'] ?: 0) . ' Report') ?>: <?= htmlspecialchars($report['title']) ?></a>
                  <?php endforeach; ?>
                </details>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    </div>
  </main>
</body>
</html>
