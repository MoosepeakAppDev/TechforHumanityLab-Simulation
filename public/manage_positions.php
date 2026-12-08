<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);
$message = (string)($_SESSION['position_message'] ?? '');
unset($_SESSION['position_message']);
$messageClass = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    try {
        $_SESSION['position_message'] = manageSimulationPosition($pdo, $user, (string)($_POST['action'] ?? ''), (int)($_POST['id'] ?? 0), (string)($_POST['name'] ?? ''), (string)($_POST['sector'] ?? ''), (int)($_POST['replacement_id'] ?? 0));
        header('Location: ' . appUrl('public/manage_positions.php'));
        exit;
    } catch (Throwable $e) {
        $message = $e->getMessage();
        $messageClass = 'error';
    }
}
$positions = $pdo->query('SELECT p.*, (SELECT COUNT(*) FROM users u WHERE u.position = p.name) AS assigned_users FROM simulation_positions p ORDER BY p.is_active DESC, p.name ASC')->fetchAll();
$sectors = calibratableSectorLabels();
$activePositions = array_filter($positions, static fn($position) => (int)$position['is_active'] === 1);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Manage Positions</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
  <style>
.positions-management {
  text-align: left;
}
.positions-management .inline-edit-toggle {
  margin-top: 0.65rem;
}
.positions-management .inline-edit-toggle summary {
  display: grid;
  grid-template-columns: 1rem minmax(0, 1fr) minmax(9rem, 0.4fr) 9rem;
  align-items: center;
  justify-items: start;
  width: 100%;
  gap: 0.8rem;
  padding: 0.9rem 1rem;
  text-align: left;
  list-style: none;
}
.positions-management .inline-edit-toggle summary::-webkit-details-marker {
  display: none;
}
.positions-management .position-toggle-icon {
  font-size: 1.4rem;
  line-height: 1;
  text-align: center;
}
.positions-management .inline-edit-toggle[open] .position-toggle-icon {
  transform: rotate(90deg);
}
.positions-management .position-name {
  justify-self: start;
  text-align: left;
  overflow-wrap: anywhere;
}
.positions-management .position-sector,
.positions-management .position-assigned {
  justify-self: start;
  text-align: left;
  font-size: 0.9rem;
  font-weight: 400;
}
.positions-management .manage-edit-form {
  margin: 0.8rem 0;
  padding: 1rem;
  text-align: left;
}
.positions-management .retired-position-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.8rem 0;
}
.positions-management .retired-position-row p {
  flex: 1 1 15rem;
  margin: 0;
  overflow-wrap: anywhere;
}
.positions-management .retired-position-row button {
  margin: 0;
}
@media (max-width: 700px) {
  .positions-management .inline-edit-toggle summary {
    grid-template-columns: 1rem minmax(0, 1fr);
    gap: 0.35rem 0.7rem;
  }
  .positions-management .position-sector,
  .positions-management .position-assigned {
    grid-column: 2;
  }
}
  </style>
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div><h1>Manage Positions</h1><p>Add, edit, retire, and restore simulation positions</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container positions-management">
    <?php if ($message !== ''): ?><p class="<?= htmlspecialchars($messageClass) ?>" role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="card">
      <h2>Position Management</h2>
      <p>Renaming a position updates everyone assigned to it. Previous reports keep their original position and sector labels. Retired positions disappear from assignment and registration choices and can be restored here.</p>
      <p>To split a position, add the new positions, use <a href="<?= htmlspecialchars(appUrl('public/manage_roles.php')) ?>">Manage Roles</a> to assign each person, then retire the combined position. You can also move everyone to one replacement when retiring it.</p>
      <p><a href="<?= htmlspecialchars(appUrl('public/role_sector_calibration.php')) ?>">Role / Sector Calibration</a> · <a href="<?= htmlspecialchars(appUrl('public/positions.php')) ?>">View available positions</a></p>
    </section>
    <section class="card">
      <h2>Add Position</h2>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add">
        <label for="new-position-name">Position name</label>
        <input id="new-position-name" name="name" maxlength="255" required placeholder="e.g. State Emergency Manager">
        <label for="new-position-sector">Sector</label>
        <select id="new-position-sector" name="sector" required>
          <?php foreach ($sectors as $key => $label): ?>
            <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit">Add Position</button>
      </form>
    </section>
    <section class="card">
      <h2>Active Positions (<?= count($activePositions) ?>)</h2>
      <?php if (!$activePositions): ?><p>No active positions. Add or restore a position to make it available for assignments.</p><?php endif; ?>
      <?php foreach ($activePositions as $position): ?>
        <?php $id = (int)$position['id']; $currentSector = positionSectorChannel($pdo, $position['name']); ?>
        <details class="inline-edit-toggle">
          <summary>
            <span class="position-toggle-icon" aria-hidden="true">›</span>
            <strong class="position-name"><?= htmlspecialchars($position['name']) ?></strong>
            <span class="position-sector"><?= htmlspecialchars(CHAT_CHANNELS[$currentSector] ?? $currentSector) ?></span>
            <span class="position-assigned"><?= (int)$position['assigned_users'] ?> assigned users</span>
          </summary>
          <form method="post" class="manage-edit-form open">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $id ?>">
            <label for="position-name-<?= $id ?>">Position name</label>
            <input id="position-name-<?= $id ?>" name="name" value="<?= htmlspecialchars($position['name']) ?>" maxlength="255" required>
            <label for="position-sector-<?= $id ?>">Sector</label>
            <select id="position-sector-<?= $id ?>" name="sector" required>
              <?php foreach ($sectors as $key => $label): ?>
                <option value="<?= htmlspecialchars($key) ?>" <?= $key === $currentSector ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit">Save Position</button>
          </form>
          <form method="post" class="manage-edit-form open">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="retire">
            <input type="hidden" name="id" value="<?= $id ?>">
            <label for="replacement-<?= $id ?>">Move assigned users to</label>
            <select id="replacement-<?= $id ?>" name="replacement_id" <?= (int)$position['assigned_users'] > 0 ? 'required' : '' ?>>
              <option value="">No replacement (only when no users are assigned)</option>
              <?php foreach ($activePositions as $replacement): ?>
                <?php if ((int)$replacement['id'] === $id) continue; ?>
                <option value="<?= (int)$replacement['id'] ?>"><?= htmlspecialchars($replacement['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit">Retire Position</button>
          </form>
        </details>
      <?php endforeach; ?>
    </section>
    <section class="card">
      <h2>Retired Positions</h2>
      <?php $retired = array_filter($positions, static fn($position) => !(int)$position['is_active']); ?>
      <?php if (!$retired): ?><p>No retired positions.</p><?php endif; ?>
      <?php foreach ($retired as $position): ?>
        <form method="post" class="retired-position-row">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="restore">
          <input type="hidden" name="id" value="<?= (int)$position['id'] ?>">
          <p><?= htmlspecialchars($position['name']) ?></p>
          <button type="submit">Restore Position</button>
        </form>
      <?php endforeach; ?>
    </section>
  </main>
</body>
</html>
