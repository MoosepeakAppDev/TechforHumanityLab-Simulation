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

$resetOptions = [
    'reports' => 'Reports and review comments',
    'chat_messages' => 'Public chat messages',
    'private_messages' => 'Private messages',
    'activity_events' => 'Activity feed',
    'point_events' => 'Engagement points',
    'report_versions' => 'Report version history',
    'report_rubric_scores' => 'Report rubric scores',
    'report_rubric_score_items' => 'Configured rubric score items',
    'broadcast_messages' => 'Teacher broadcasts',
    'student_reflections' => 'Student reflections',
    'notifications' => 'Notifications',
    'timeline_events' => 'Timeline events',
    'submission_deadlines' => 'Submission deadlines',
    'scenario_templates' => 'Scenario templates',
    'observer_notes' => 'Instructor observer notes',
    'audit_log' => 'Audit log',
    'media_library' => 'Media library',
    'rubric_criteria' => 'Rubric configuration',
    'role_sector_overrides' => 'Role/sector calibration',
    'news_items' => 'Scheduled news articles',
    'map_injects' => 'Map incidents',
    'profile_pictures' => 'Profile pictures',
];

function resetRowCounts(PDO $pdo): array {
    $tables = [
        'reports',
        'report_news_links',
        'report_inject_links',
        'report_feedback',
        'chat_messages',
        'private_messages',
        'activity_events',
        'point_events',
        'report_versions',
        'report_rubric_scores',
        'report_rubric_score_items',
        'broadcast_messages',
        'student_reflections',
        'notifications',
        'timeline_events',
        'submission_deadlines',
        'scenario_templates',
        'observer_notes',
        'audit_log',
        'media_library',
        'rubric_criteria',
        'role_sector_overrides',
        'news_items',
        'map_injects',
        'users',
    ];
    $counts = [];
    foreach ($tables as $table) {
        $stmt = $pdo->query("SELECT COUNT(*) FROM `$table`");
        $counts[$table] = (int)$stmt->fetchColumn();
    }
    $stmt = $pdo->query('SELECT COUNT(*) FROM users WHERE profile_image_path IS NOT NULL AND profile_image_path <> ""');
    $counts['profile_pictures'] = (int)$stmt->fetchColumn();

    return $counts;
}

function removeResetInjectUploads(PDO $pdo): void {
    $stmt = $pdo->query('SELECT image_path FROM map_injects WHERE image_path IS NOT NULL AND image_path <> ""');
    $uploadDir = realpath(dirname(__DIR__) . '/assets/uploads/map-injects');
    if ($uploadDir === false) {
        return;
    }

    foreach ($stmt->fetchAll() as $row) {
        $imagePath = (string)($row['image_path'] ?? '');
        $filePath = realpath(dirname(__DIR__) . '/' . ltrim($imagePath, '/'));
        if ($filePath !== false && strpos($filePath, $uploadDir . DIRECTORY_SEPARATOR) === 0 && is_file($filePath)) {
            unlink($filePath);
        }
    }
}

function removeResetProfilePictures(PDO $pdo): void {
    $stmt = $pdo->query('SELECT profile_image_path FROM users WHERE profile_image_path IS NOT NULL AND profile_image_path <> ""');
    $uploadDir = realpath(dirname(__DIR__) . '/assets/uploads/profile-pictures');
    if ($uploadDir === false) {
        return;
    }

    foreach ($stmt->fetchAll() as $row) {
        $imagePath = (string)($row['profile_image_path'] ?? '');
        $filePath = realpath(dirname(__DIR__) . '/' . ltrim($imagePath, '/'));
        if ($filePath !== false && strpos($filePath, $uploadDir . DIRECTORY_SEPARATOR) === 0 && is_file($filePath)) {
            unlink($filePath);
        }
    }
}

$counts = resetRowCounts($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $backupConfirmed = !empty($_POST['backup_confirmed']);
    $resetConfirmed = !empty($_POST['reset_confirmed']);
    $confirmationText = trim($_POST['confirmation_text'] ?? '');
    $selectedOptions = array_values(array_filter((array)($_POST['reset_options'] ?? []), static function ($option) use ($resetOptions) {
        return array_key_exists($option, $resetOptions);
    }));
    $resetState = !empty($_POST['reset_state']);

    if (!$backupConfirmed || !$resetConfirmed || $confirmationText !== 'RESET SIMULATION') {
        $message = 'Please confirm that backups are complete, check the reset verification box, and type RESET SIMULATION exactly.';
        $messageClass = 'error';
    } elseif (!$selectedOptions && !$resetState) {
        $message = 'Select at least one reset action.';
        $messageClass = 'error';
    } else {
        try {
            $pdo->beginTransaction();

            if (in_array('reports', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM report_news_links');
                $pdo->exec('DELETE FROM report_inject_links');
                $pdo->exec('DELETE FROM report_feedback');
                $pdo->exec('DELETE FROM report_versions');
                $pdo->exec('DELETE FROM report_rubric_scores');
                $pdo->exec('DELETE FROM report_rubric_score_items');
                $pdo->exec('DELETE FROM reports');
            }
            if (in_array('chat_messages', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM chat_messages');
            }
            if (in_array('private_messages', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM private_messages');
            }
            if (in_array('activity_events', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM activity_events');
            }
            if (in_array('point_events', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM point_events');
            }
            if (in_array('report_versions', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM report_versions');
            }
            if (in_array('report_rubric_scores', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM report_rubric_scores');
            }
            if (in_array('report_rubric_score_items', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM report_rubric_score_items');
            }
            if (in_array('broadcast_messages', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM broadcast_messages');
            }
            if (in_array('student_reflections', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM student_reflections');
            }
            if (in_array('notifications', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM notifications');
            }
            if (in_array('timeline_events', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM timeline_events');
            }
            if (in_array('submission_deadlines', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM submission_deadlines');
            }
            if (in_array('scenario_templates', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM scenario_templates');
            }
            if (in_array('observer_notes', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM observer_notes');
            }
            if (in_array('audit_log', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM audit_log');
            }
            if (in_array('media_library', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM media_library');
            }
            if (in_array('rubric_criteria', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM rubric_criteria');
            }
            if (in_array('role_sector_overrides', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM role_sector_overrides');
            }
            if (in_array('news_items', $selectedOptions, true)) {
                $pdo->exec('DELETE FROM news_reads');
                $pdo->exec('DELETE FROM report_news_links');
                $pdo->exec('DELETE FROM news_items');
            }
            if (in_array('map_injects', $selectedOptions, true)) {
                removeResetInjectUploads($pdo);
                $pdo->exec('DELETE FROM incident_reads');
                $pdo->exec('DELETE FROM report_inject_links');
                $pdo->exec('DELETE FROM map_injects');
            }
            if (in_array('profile_pictures', $selectedOptions, true)) {
                removeResetProfilePictures($pdo);
                $pdo->exec('UPDATE users SET profile_image_path = NULL');
            }
            if ($resetState) {
                setSimulationSetting($pdo, 'current_day', '1');
                setSimulationSetting($pdo, 'simulation_state', 'not_started');
                $pdo->exec("DELETE FROM simulation_settings WHERE setting_key LIKE 'submission_reminders_sent_day_%'");
            }

            $pdo->commit();
            bumpChangeScopes(['g']); // every open page refreshes its badges and feeds
            logActivity($pdo, 'simulation_reset', 'Simulation reset completed', implode(', ', $selectedOptions) . ($resetState ? ', reset_state' : ''), $user, 'public/reset_simulation.php');
            $message = 'Simulation reset completed.';
            $counts = resetRowCounts($pdo);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = 'Reset failed: ' . $e->getMessage();
            $messageClass = 'error';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Reset Simulation</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Reset Simulation</h1>
      <p>Start a fresh exercise while preserving roster and templates by default</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>

    <section class="card danger-zone">
      <h2>Before Resetting</h2>
      <p>This action permanently deletes selected live exercise records from the database. Download a full backup before continuing.</p>
      <p>
        <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?format=zip')) ?>">Download Full Backup ZIP</a>
        <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?format=media_zip')) ?>">Download Media Library ZIP</a>
        <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=all')) ?>">Download Full Backup CSV</a>
      </p>
    </section>

    <section class="dashboard-grid">
      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Reset Options</h2>
        </div>
        <form method="post" onsubmit="return confirm('Reset selected simulation data? This cannot be undone from the portal.');">
          <?= csrfField() ?>
          <div class="reset-option-grid">
            <?php foreach ($resetOptions as $option => $label): ?>
              <?php
                $defaultChecked = in_array($option, ['reports', 'chat_messages', 'private_messages', 'activity_events', 'point_events', 'report_versions', 'report_rubric_scores', 'broadcast_messages', 'notifications'], true);
              ?>
              <label class="checkbox-row reset-option">
                <input type="checkbox" name="reset_options[]" value="<?= htmlspecialchars($option) ?>" <?= $defaultChecked ? 'checked' : '' ?>>
                <span>
                  <?= htmlspecialchars($label) ?>
                  <small><?= (int)($counts[$option] ?? 0) ?> record<?= (int)($counts[$option] ?? 0) === 1 ? '' : 's' ?></small>
                </span>
              </label>
            <?php endforeach; ?>
          </div>
          <label class="checkbox-row reset-option">
            <input type="checkbox" name="reset_state" value="1" checked>
            <span>Reset simulation day/state<small>Sets day to 1 and state to Not Started</small></span>
          </label>
          <label class="checkbox-row reset-option">
            <input type="checkbox" name="backup_confirmed" value="1" required>
            <span>I confirm that backups/exports of all needed data have been made.</span>
          </label>
          <label class="checkbox-row reset-option">
            <input type="checkbox" name="reset_confirmed" value="1" required>
            <span>I understand this will permanently clear the selected simulation records.</span>
          </label>
          <label>Type RESET SIMULATION to confirm</label>
          <input type="text" name="confirmation_text" required>
          <button type="submit" class="danger-button">Reset Selected Simulation Data</button>
        </form>
      </article>
      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2>Kept By Default</h2>
        </div>
        <div class="feed-list">
          <div class="feed-item">
            <strong>Users and roles</strong>
            <p><?= (int)$counts['users'] ?> participant account<?= (int)$counts['users'] === 1 ? '' : 's' ?> kept.</p>
          </div>
          <div class="feed-item">
            <strong>News and inject templates</strong>
            <p>CSV templates in the docs folder are not affected. Scheduled news and map incidents are kept unless selected.</p>
          </div>
          <div class="feed-item">
            <strong>Database configuration</strong>
            <p>Install settings and administrator accounts are preserved.</p>
          </div>
        </div>
      </article>
    </section>
  </main>
</body>
</html>
