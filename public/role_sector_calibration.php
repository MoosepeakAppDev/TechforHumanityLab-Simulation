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
$message = '';
$messageClass = 'success';
$sectorOptions = calibratableSectorLabels();

function assignedUserCount(PDO $pdo, string $position): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE position = ?');
    $stmt->execute([$position]);
    return (int)$stmt->fetchColumn();
}

function reportCountForPosition(PDO $pdo, string $position): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM reports WHERE submitter_position = ?');
    $stmt->execute([$position]);
    return (int)$stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $positions = (array)($_POST['position'] ?? []);
    $sectors = (array)($_POST['sector_channel'] ?? []);
    $recalculateReports = !empty($_POST['recalculate_reports']);
    $saved = 0;
    $reportUpdates = 0;

    try {
        $pdo->beginTransaction();
        $upsert = $pdo->prepare('INSERT INTO role_sector_overrides (position, sector_channel, updated_by_user_id, updated_by_name) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE sector_channel = VALUES(sector_channel), updated_by_user_id = VALUES(updated_by_user_id), updated_by_name = VALUES(updated_by_name)');
        $delete = $pdo->prepare('DELETE FROM role_sector_overrides WHERE position = ?');
        $reportUpdate = $pdo->prepare('UPDATE reports SET submitter_sector = ? WHERE submitter_position = ?');

        foreach ($positions as $index => $position) {
            $position = (string)$position;
            if (!in_array($position, simulationPositions($pdo), true)) {
                continue;
            }
            $sector = (string)($sectors[$index] ?? '');
            if (!array_key_exists($sector, $sectorOptions)) {
                continue;
            }
            $inferred = defaultChatChannelForPosition($position);
            if ($sector === $inferred) {
                $delete->execute([$position]);
            } else {
                $upsert->execute([$position, $sector, (int)$user['id'], $user['full_name']]);
            }
            $saved++;
            if ($recalculateReports) {
                $reportUpdate->execute([CHAT_CHANNELS[$sector] ?? $sector, $position]);
                $reportUpdates += $reportUpdate->rowCount();
            }
        }

        $pdo->commit();
        logActivity($pdo, 'role_sector_calibrated', 'Role/sector calibration updated', $saved . ' role mappings reviewed. ' . $reportUpdates . ' report rows recalculated.', $user, 'public/role_sector_calibration.php');
        $message = $saved . ' role mappings saved.' . ($recalculateReports ? ' ' . $reportUpdates . ' existing report rows recalculated.' : '');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = 'Calibration failed: ' . $e->getMessage();
        $messageClass = 'error';
    }
}

$overrideStmt = $pdo->query('SELECT * FROM role_sector_overrides');
$overrides = [];
foreach ($overrideStmt->fetchAll() as $override) {
    $overrides[$override['position']] = $override;
}

$summary = [];
foreach ($sectorOptions as $sectorKey => $label) {
    $summary[$sectorKey] = ['label' => $label, 'roles' => 0, 'assigned_users' => 0, 'reports' => 0];
}
foreach (simulationPositions($pdo) as $position) {
    $sector = positionSectorChannel($pdo, $position);
    if (!isset($summary[$sector])) {
        continue;
    }
    $summary[$sector]['roles']++;
    $summary[$sector]['assigned_users'] += assignedUserCount($pdo, $position);
    $summary[$sector]['reports'] += reportCountForPosition($pdo, $position);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Role / Sector Calibration</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div>
      <h1>Role / Sector Calibration</h1>
      <p>Align simulation roles with sector chat, broadcasts, reports, and dashboards</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <p><a href="<?= htmlspecialchars(appUrl('public/manage_positions.php')) ?>">Manage Positions</a> — add, rename, or retire simulation positions.</p>
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>

    <section class="metric-strip">
      <?php foreach ($summary as $item): ?>
        <article>
          <span><?= htmlspecialchars($item['label']) ?></span>
          <strong><?= (int)$item['roles'] ?></strong>
          <small><?= (int)$item['assigned_users'] ?> users · <?= (int)$item['reports'] ?> reports</small>
        </article>
      <?php endforeach; ?>
    </section>

    <form method="post" class="card">
      <?= csrfField() ?>
      <div class="panel-heading">
        <h2>Role Mappings</h2>
        <button type="submit">Save Calibration</button>
      </div>
      <label class="checkbox-row reset-option">
        <input type="checkbox" name="recalculate_reports" value="1">
        <span>Recalculate existing report sector labels from these mappings</span>
      </label>
      <div class="calibration-table" role="table" aria-label="Role sector mappings">
        <div class="calibration-row calibration-head" role="row">
          <strong role="columnheader">Simulation Role</strong>
          <strong role="columnheader">Current Sector</strong>
          <strong role="columnheader">Inferred</strong>
          <strong role="columnheader">Usage</strong>
        </div>
        <?php foreach (simulationPositions($pdo) as $index => $position): ?>
          <?php
            $inferred = defaultChatChannelForPosition($position);
            $current = positionSectorChannel($pdo, $position);
            $hasOverride = isset($overrides[$position]);
            $assigned = assignedUserCount($pdo, $position);
            $reports = reportCountForPosition($pdo, $position);
          ?>
          <div class="calibration-row <?= $hasOverride ? 'has-override' : '' ?>" role="row">
            <label role="cell">
              <?= htmlspecialchars($position) ?>
              <input type="hidden" name="position[]" value="<?= htmlspecialchars($position) ?>">
              <?php if ($hasOverride): ?><small>Manual override</small><?php endif; ?>
            </label>
            <label role="cell">
              <select name="sector_channel[]">
                <?php foreach ($sectorOptions as $sectorKey => $sectorLabel): ?>
                  <option value="<?= htmlspecialchars($sectorKey) ?>" <?= $current === $sectorKey ? 'selected' : '' ?>><?= htmlspecialchars($sectorLabel) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <span role="cell"><?= htmlspecialchars(CHAT_CHANNELS[$inferred] ?? $inferred) ?></span>
            <span role="cell"><?= (int)$assigned ?> users · <?= (int)$reports ?> reports</span>
          </div>
        <?php endforeach; ?>
      </div>
      <button type="submit">Save Calibration</button>
    </form>
  </main>
</body>
</html>
