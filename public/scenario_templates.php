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

function tableRows(PDO $pdo, string $sql): array {
    return $pdo->query($sql)->fetchAll();
}

function buildScenarioPackage(PDO $pdo): array {
    return [
        'version' => 1,
        'saved_at' => date('c'),
        'settings' => [
            'current_day' => getCurrentSimulationDay($pdo),
            'simulation_state' => getSimulationState($pdo),
            'student_engagement_dashboard_enabled' => studentEngagementDashboardEnabled($pdo) ? '1' : '0',
            'student_engagement_rank_enabled' => studentEngagementRankEnabled($pdo) ? '1' : '0',
            'public_registration_enabled' => publicRegistrationEnabled($pdo) ? '1' : '0',
        ],
        'rubric' => [
            'accuracy',
            'timeliness',
            'collaboration',
            'clarity',
            'use_of_evidence_news_injects',
        ],
        'roster' => tableRows($pdo, 'SELECT full_name, email, role, position, bio, location, timezone FROM users ORDER BY full_name ASC'),
        'news' => tableRows($pdo, 'SELECT headline, body, release_day, source_date, image_path, media_id FROM news_items ORDER BY release_day ASC, COALESCE(source_date, "9999-12-31") ASC, headline ASC'),
        'injects' => tableRows($pdo, 'SELECT title, description, location, latitude, longitude, image_path, release_day FROM map_injects ORDER BY release_day ASC, title ASC'),
        'deadlines' => tableRows($pdo, 'SELECT title, due_day, due_time, is_active FROM submission_deadlines ORDER BY due_day ASC, due_time ASC, title ASC'),
        'simulation_positions' => tableRows($pdo, 'SELECT name, is_active FROM simulation_positions ORDER BY name ASC'),
        'role_sector_overrides' => tableRows($pdo, 'SELECT position, sector_channel FROM role_sector_overrides ORDER BY position ASC'),
        'timeline' => tableRows($pdo, 'SELECT title, description FROM timeline_events ORDER BY created_at ASC'),
    ];
}

function applyScenarioPackage(PDO $pdo, array $package, bool $includeRoster, string $rosterPassword): array {
    $counts = [];
    if (isset($package['simulation_positions']) && is_array($package['simulation_positions'])) {
        $counts[] = restorePositionCatalog($pdo, $package['simulation_positions']) . ' positions';
    }

    if ($includeRoster && isset($package['roster']) && is_array($package['roster'])) {
        $hash = password_hash($rosterPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position, bio, location, timezone, force_password_change) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), role = VALUES(role), position = VALUES(position), bio = VALUES(bio), location = VALUES(location), timezone = VALUES(timezone)');
        $count = 0;
        foreach ($package['roster'] as $row) {
            $positionName = trim((string)($row['position'] ?? ''));
            if ($positionName !== '') { restorePositionCatalog($pdo, [['name' => $positionName]]); }
            $email = trim((string)($row['email'] ?? ''));
            $name = trim((string)($row['full_name'] ?? ''));
            if ($email === '' || $name === '') {
                continue;
            }
            $role = in_array(($row['role'] ?? 'student'), ['student', 'red_team', 'admin'], true) ? $row['role'] : 'student';
            $stmt->execute([$name, $email, $hash, $role, $row['position'] ?? 'Participant', $row['bio'] ?? null, $row['location'] ?? null, $row['timezone'] ?? null]);
            $count++;
        }
        $counts[] = $count . ' roster records';
    }
        $hash = password_hash($rosterPassword, PASSWORD_DEFAULT);

    if (isset($package['news']) && is_array($package['news'])) {
        $pdo->exec('DELETE FROM report_news_links');
        $pdo->exec('DELETE FROM news_items');
        $stmt = $pdo->prepare('INSERT INTO news_items (headline, body, release_day, source_date, image_path, media_id) VALUES (?, ?, ?, ?, ?, ?)');
        $count = 0;
        foreach ($package['news'] as $row) {
            if (trim((string)($row['headline'] ?? '')) === '') {
                continue;
            }
            $stmt->execute([$row['headline'], $row['body'] ?? '', max(1, min(5, (int)($row['release_day'] ?? 1))), $row['source_date'] ?? null, safeStoredResourcePath($row['image_path'] ?? null), !empty($row['media_id']) ? (int)$row['media_id'] : null]);
            $count++;
        }
        $counts[] = $count . ' news articles';
    }

    if (isset($package['injects']) && is_array($package['injects'])) {
        $pdo->exec('DELETE FROM report_inject_links');
        $pdo->exec('DELETE FROM map_injects');
        $stmt = $pdo->prepare('INSERT INTO map_injects (title, description, location, latitude, longitude, image_path, release_day) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $count = 0;
        foreach ($package['injects'] as $row) {
            if (trim((string)($row['title'] ?? '')) === '') {
                continue;
            }
            $stmt->execute([
                $row['title'],
                $row['description'] ?? '',
                $row['location'] ?? '',
                is_numeric($row['latitude'] ?? null) ? (float)$row['latitude'] : null,
                is_numeric($row['longitude'] ?? null) ? (float)$row['longitude'] : null,
                safeStoredResourcePath($row['image_path'] ?? null),
                max(1, min(5, (int)($row['release_day'] ?? 1))),
            ]);
            $count++;
        }
        $counts[] = $count . ' map injects';
    }

    if (isset($package['deadlines']) && is_array($package['deadlines'])) {
        $pdo->exec('DELETE FROM submission_deadlines');
        $stmt = $pdo->prepare('INSERT INTO submission_deadlines (title, due_day, due_time, is_active) VALUES (?, ?, ?, ?)');
        $count = 0;
        foreach ($package['deadlines'] as $row) {
            if (trim((string)($row['title'] ?? '')) === '') {
                continue;
            }
            $stmt->execute([$row['title'], max(1, min(5, (int)($row['due_day'] ?? 1))), $row['due_time'] ?? null, !empty($row['is_active']) ? 1 : 0]);
            $count++;
        }
        $counts[] = $count . ' deadlines';
    }

    if (isset($package['role_sector_overrides']) && is_array($package['role_sector_overrides'])) {
        $pdo->exec('DELETE FROM role_sector_overrides');
        $stmt = $pdo->prepare('INSERT INTO role_sector_overrides (position, sector_channel, updated_by_name) VALUES (?, ?, ?)');
        $count = 0;
        foreach ($package['role_sector_overrides'] as $row) {
            if (!in_array(($row['position'] ?? ''), $pdo->query('SELECT name FROM simulation_positions')->fetchAll(PDO::FETCH_COLUMN), true) || !array_key_exists(($row['sector_channel'] ?? ''), CHAT_CHANNELS)) {
                continue;
            }
            $stmt->execute([$row['position'], $row['sector_channel'], 'Scenario Template']);
            $count++;
        }
        $counts[] = $count . ' sector overrides';
    }

    if (isset($package['timeline']) && is_array($package['timeline'])) {
        $pdo->exec('DELETE FROM timeline_events');
        $stmt = $pdo->prepare('INSERT INTO timeline_events (title, description) VALUES (?, ?)');
        $count = 0;
        foreach ($package['timeline'] as $row) {
            if (trim((string)($row['title'] ?? '')) === '') {
                continue;
            }
            $stmt->execute([$row['title'], $row['description'] ?? '']);
            $count++;
        }
        $counts[] = $count . ' timeline events';
    }

    if (isset($package['settings']) && is_array($package['settings'])) {
        if (isset($package['settings']['current_day'])) {
            setSimulationSetting($pdo, 'current_day', (string)max(1, min(5, (int)$package['settings']['current_day'])));
        }
        if (isset($package['settings']['simulation_state']) && array_key_exists($package['settings']['simulation_state'], simulationStates())) {
            setSimulationSetting($pdo, 'simulation_state', $package['settings']['simulation_state']);
        }
        foreach (['student_engagement_dashboard_enabled', 'student_engagement_rank_enabled', 'public_registration_enabled'] as $settingKey) {
            if (isset($package['settings'][$settingKey])) {
                setSimulationSetting($pdo, $settingKey, $package['settings'][$settingKey] === '1' ? '1' : '0');
            }
        }
        $counts[] = 'settings';
    }

    return $counts;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save') {
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            if ($name === '') {
                throw new RuntimeException('Please provide a template name.');
            }
            $package = buildScenarioPackage($pdo);
            $stmt = $pdo->prepare('INSERT INTO scenario_templates (name, description, package_json, created_by_user_id, created_by_name) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$name, $description ?: null, json_encode($package, JSON_PRETTY_PRINT), (int)$user['id'], $user['full_name']]);
            logActivity($pdo, 'scenario_template_saved', 'Scenario template saved: ' . $name, $description ?: null, $user, 'public/scenario_templates.php');
            $message = 'Scenario template saved.';
        } elseif ($action === 'apply') {
            $templateId = (int)($_POST['template_id'] ?? 0);
            $includeRoster = !empty($_POST['include_roster']);
            $confirmed = !empty($_POST['apply_confirmed']);
            if (!$confirmed) {
                throw new RuntimeException('Please confirm that you want to apply this template.');
            }
            $stmt = $pdo->prepare('SELECT * FROM scenario_templates WHERE id = ? LIMIT 1');
            $stmt->execute([$templateId]);
            $template = $stmt->fetch();
            if (!$template) {
                throw new RuntimeException('Template not found.');
            }
            $package = json_decode((string)$template['package_json'], true);
            if (!is_array($package)) {
                throw new RuntimeException('Template package is not valid JSON.');
            }
            $rosterPassword = (string)($_POST['roster_password'] ?? '');
            if ($includeRoster && strlen($rosterPassword) < 12) {
                throw new RuntimeException('Provide a temporary password with at least 12 characters when including the roster.');
            }
            $pdo->beginTransaction();
            $counts = applyScenarioPackage($pdo, $package, $includeRoster, $rosterPassword);
            $pdo->commit();
            logActivity($pdo, 'scenario_template_applied', 'Scenario template applied: ' . $template['name'], implode('; ', $counts), $user, 'public/scenario_templates.php');
            $message = 'Template applied: ' . implode(', ', $counts) . '.';
        } elseif ($action === 'delete') {
            $templateId = (int)($_POST['template_id'] ?? 0);
            $stmt = $pdo->prepare('DELETE FROM scenario_templates WHERE id = ?');
            $stmt->execute([$templateId]);
            $message = 'Scenario template deleted.';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = $e->getMessage();
        $messageClass = 'error';
    }
}

$templates = tableRows($pdo, 'SELECT id, name, description, created_by_name, created_at FROM scenario_templates ORDER BY created_at DESC');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Scenario Templates</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Scenario Templates</h1>
      <p>Save and reuse exercise setup packages</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2>Save Current Exercise</h2>
        </div>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save">
          <label>Template name</label>
          <input type="text" name="name" required>
          <label>Description</label>
          <textarea name="description" rows="4"></textarea>
          <button type="submit">Save Template</button>
        </form>
      </article>

      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Saved Templates</h2>
        </div>
        <div class="feed-list scroll-feed">
          <?php if (!$templates): ?><p class="empty-state">No scenario templates have been saved yet.</p><?php endif; ?>
          <?php foreach ($templates as $template): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars($template['name']) ?></strong>
              <?php if (!empty($template['description'])): ?><p><?= htmlspecialchars($template['description']) ?></p><?php endif; ?>
              <small>Saved <?= htmlspecialchars($template['created_at']) ?><?= !empty($template['created_by_name']) ? ' by ' . htmlspecialchars($template['created_by_name']) : '' ?></small>
              <div class="inline-actions">
                <form method="post" class="inline-form compact-inline-form" onsubmit="return confirm('Apply this template? Existing news, injects, deadlines, and timeline events will be replaced.');">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="apply">
                  <input type="hidden" name="template_id" value="<?= (int)$template['id'] ?>">
                  <label class="checkbox-row">
                    <input type="checkbox" name="include_roster" value="1">
                    Include roster
                  </label>
                                    <label>Temporary password for included roster</label>
                                    <input type="password" name="roster_password" minlength="12">
                  <label class="checkbox-row">
                    <input type="checkbox" name="apply_confirmed" value="1" required>
                    Confirm
                  </label>
                  <button type="submit">Apply</button>
                </form>
                <form method="post" class="inline-form compact-inline-form" onsubmit="return confirm('Delete this scenario template?');">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="template_id" value="<?= (int)$template['id'] ?>">
                  <button type="submit">Delete</button>
                </form>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
</body>
</html>
