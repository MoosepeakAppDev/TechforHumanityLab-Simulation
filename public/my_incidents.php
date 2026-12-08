<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$currentDay = getCurrentSimulationDay($pdo);
$groups = userIncidents($pdo, $user, $currentDay);
$myPositions = userPositionNames($pdo, $user);

// Incidents this user already wrote or is tagged on a report for.
[$participantSql, $participantParams] = reportParticipantCondition($pdo, $user, 'r');
$stmt = $pdo->prepare("SELECT ril.inject_id, MAX(r.status <> 'draft') AS submitted FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE $participantSql GROUP BY ril.inject_id");
$stmt->execute($participantParams);
$myReportedIncidents = array_column($stmt->fetchAll(), 'submitted', 'inject_id');

function renderIncidentCard(array $inject, array $myPositions, array $myReportedIncidents): void {
    $required = injectRequiredPositions($inject);
    $id = (int)$inject['id'];
    echo '<article class="card incident-summary-card">';
    echo '<h3><a href="' . htmlspecialchars(appUrl('public/incident.php?id=' . $id)) . '">' . htmlspecialchars($inject['title']) . '</a></h3>';
    echo '<p class="form-note">Day ' . (int)$inject['release_day'] . (trim((string)$inject['location']) !== '' ? ' · ' . htmlspecialchars($inject['location']) : '') . (!injectHasMapLocation($inject) ? ' · not on the map' : '') . '</p>';
    echo '<p>' . htmlspecialchars(mb_strimwidth((string)$inject['description'], 0, 220, '…')) . '</p>';
    if ($required) {
        echo '<p><strong>Required roles:</strong> ';
        echo implode(', ', array_map(static fn($position) => in_array($position, $myPositions, true) ? '<mark>' . htmlspecialchars($position) . '</mark>' : htmlspecialchars($position), $required));
        echo '</p>';
    }
    echo injectSupportLinksHtml($inject);
    if (isset($myReportedIncidents[$id])) {
        echo '<p class="sector-tag">' . ((int)$myReportedIncidents[$id] === 1 ? 'You have a submitted report on this incident' : 'You have a draft for this incident') . '</p>';
    }
    echo '<div class="inline-actions"><a class="button-link" href="' . htmlspecialchars(appUrl('public/incident.php?id=' . $id)) . '">Open incident</a>';
    echo '<a href="' . htmlspecialchars(appUrl('public/submit_report.php?inject_id=' . $id)) . '">Write report</a></div>';
    echo '</article>';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>My Incidents</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>My Incidents</h1><p>Active incidents for <?= htmlspecialchars(implode(' and ', $myPositions) ?: 'your role') ?> · released through Day <?= (int)$currentDay ?></p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section aria-labelledby="mine-heading">
      <h2 id="mine-heading">Needs your role (<?= count($groups['mine']) ?>)</h2>
      <?php if (!$groups['mine']): ?><p class="empty-state">No active incident lists your role as required right now.</p><?php endif; ?>
      <div class="grid"><?php foreach ($groups['mine'] as $inject) { renderIncidentCard($inject, $myPositions, $myReportedIncidents); } ?></div>
    </section>
    <section aria-labelledby="open-heading">
      <h2 id="open-heading">Open to any role (<?= count($groups['open']) ?>)</h2>
      <?php if (!$groups['open']): ?><p class="empty-state">None.</p><?php endif; ?>
      <div class="grid"><?php foreach ($groups['open'] as $inject) { renderIncidentCard($inject, $myPositions, $myReportedIncidents); } ?></div>
    </section>
    <details class="card">
      <summary>Incidents for other roles (<?= count($groups['other']) ?>)</summary>
      <div class="grid"><?php foreach ($groups['other'] as $inject) { renderIncidentCard($inject, $myPositions, $myReportedIncidents); } ?></div>
    </details>
  </main>
</body>
</html>
