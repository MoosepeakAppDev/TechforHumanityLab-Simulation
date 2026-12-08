<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

$stmt = $pdo->query('SELECT id, full_name, email, role, position FROM users WHERE is_suspended = 0 ORDER BY full_name');
$participants = $stmt->fetchAll();
$sectorOptions = sectorLabels() + ['red_team_ops' => 'Red Team', 'admin' => 'Administrators', 'all' => 'General / Unassigned'];
$selectedSector = (string)($_GET['sector'] ?? '');
if (!array_key_exists($selectedSector, $sectorOptions)) {
    $selectedSector = '';
}
$roleLabels = $auth->getRoles();
$participantCount = count($participants);
$participants = array_values(array_filter(array_map(static function ($participant) use ($pdo, $sectorOptions) {
    if ($participant['role'] === 'red_team') {
        $sector = 'red_team_ops';
    } elseif ($participant['role'] === 'admin') {
        $sector = 'admin';
    } else {
        $sector = positionSectorChannel($pdo, (string)($participant['position'] ?? ''));
    }
    $participant['sector'] = $sector;
    $participant['sector_label'] = $sectorOptions[$sector] ?? 'General / Unassigned';
    return $participant;
}, $participants), static function ($participant) use ($selectedSector) {
    return $selectedSector === '' || $participant['sector'] === $selectedSector;
}));

function rosterPositionLabel(array $participant): string {
    if (($participant['role'] ?? '') === 'admin' && trim((string)($participant['position'] ?? '')) === '') {
        return 'Administrator account';
    }

    return trim((string)($participant['position'] ?? '')) ?: 'No simulation role assigned';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Simulation Roster</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
  <style>
    .roster-sector-field {
      display: grid;
      gap: 0.5rem;
    }
    .roster-sector-field label {
      margin: 0;
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div><h1>Simulation Roster</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <h2>Exercise Participants</h2>
    <form method="get" class="card queue-filter-bar">
      <div class="roster-sector-field">
        <label for="roster-sector">Filter by sector</label>
        <select id="roster-sector" name="sector">
          <option value="">All sectors</option>
          <?php foreach ($sectorOptions as $sector => $label): ?>
            <option value="<?= htmlspecialchars($sector) ?>" <?= $selectedSector === $sector ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="inline-actions">
        <button type="submit">Apply Filter</button>
        <?php if ($selectedSector !== ''): ?><a href="<?= htmlspecialchars(appUrl('public/roster.php')) ?>">Clear filter</a><?php endif; ?>
      </div>
    </form>
    <p class="form-note"><?= count($participants) ?> of <?= (int)$participantCount ?> participants<?= $selectedSector !== '' ? ' · ' . htmlspecialchars($sectorOptions[$selectedSector]) : '' ?></p>
    <?php if (!$participants): ?><p class="empty-state">No participants match this sector.</p><?php endif; ?>
    <div class="grid">
      <?php foreach ($participants as $participant): ?>
        <article class="card">
          <h3><a href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . (int)$participant['id'])) ?>"><?= htmlspecialchars($participant['full_name']) ?></a></h3>
          <p><strong>Email:</strong> <?= htmlspecialchars($participant['email']) ?></p>
          <p><strong>Role:</strong> <?= htmlspecialchars($roleLabels[$participant['role']] ?? $participant['role']) ?></p>
          <p><strong>Simulation role:</strong> <?= htmlspecialchars(rosterPositionLabel($participant)) ?></p>
          <p><strong>Sector:</strong> <?= htmlspecialchars($participant['sector_label']) ?></p>
          <div class="inline-actions">
            <a class="button-link" href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . (int)$participant['id'])) ?>">View profile</a>
            <?php if ((int)$participant['id'] !== (int)$user['id']): ?>
              <a class="button-link" href="<?= htmlspecialchars(appUrl('public/messages.php?recipient_type=individual&recipient_id=' . (int)$participant['id'])) ?>" aria-label="Message <?= htmlspecialchars($participant['full_name']) ?>">Message</a>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </main>
</body>
</html>
