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
$restoreOptions = [
    'participant_roster' => 'Participant roster',
    'news_release_schedule' => 'News release schedule',
    'injects' => 'Map incidents',
    'submission_deadlines' => 'Submission deadlines',
    'simulation_positions' => 'Simulation positions (merge with current catalog)',
    'role_sector_overrides' => 'Role/sector calibration',
    'timeline' => 'Timeline',
    'scenario_templates' => 'Scenario templates',
    'observer_notes' => 'Instructor observer notes',
];

function uploadedBackupCsvPath(array $file): string {
    if (empty($file['name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Please upload a backup CSV or ZIP file.');
    }
    if (($file['size'] ?? 0) > 20 * 1024 * 1024) {
        throw new RuntimeException('Backup uploads must be 20 MB or smaller.');
    }
    if (!is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('The uploaded backup was not accepted.');
    }

    $name = strtolower((string)$file['name']);
    if (substr($name, -4) === '.csv') {
        return (string)$file['tmp_name'];
    }

    if (substr($name, -4) === '.zip') {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('ZIP restore requires the PHP ZipArchive extension. Upload the full backup CSV instead.');
        }
        $zip = new ZipArchive();
        if ($zip->open((string)$file['tmp_name']) !== true) {
            throw new RuntimeException('The ZIP backup could not be opened.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if ($entry && strtolower(substr($entry, -4)) === '.csv') {
                $stat = $zip->statIndex($i);
                if (($stat['size'] ?? 0) > 20 * 1024 * 1024) {
                    $zip->close();
                    throw new RuntimeException('The CSV inside the ZIP backup is too large.');
                }
                $csv = tempnam(sys_get_temp_dir(), 'sim_restore_');
                $contents = $zip->getFromIndex($i);
                $zip->close();
                if ($contents === false || $csv === false || file_put_contents($csv, $contents) === false) {
                    throw new RuntimeException('The CSV inside the ZIP could not be extracted.');
                }
                return $csv;
            }
        }
        $zip->close();
        throw new RuntimeException('No CSV file was found inside that ZIP backup.');
    }

    throw new RuntimeException('Please upload a CSV or ZIP backup file.');
}

function pastedBackupCsvPath(string $contents): string {
    $contents = trim($contents);
    if ($contents === '') {
        throw new RuntimeException('Please upload a backup CSV or ZIP file, or paste the full backup CSV contents.');
    }
    if (strlen($contents) > 20 * 1024 * 1024) {
        throw new RuntimeException('Pasted backup CSV contents must be 20 MB or smaller.');
    }
    if (strpos($contents, 'SECTION,') === false && strpos($contents, "\"SECTION\",") === false) {
        throw new RuntimeException('The pasted backup does not look like a full simulation backup CSV.');
    }

    $csv = tempnam(sys_get_temp_dir(), 'sim_restore_paste_');
    if ($csv === false || file_put_contents($csv, $contents . "\n") === false) {
        throw new RuntimeException('The pasted backup CSV could not be prepared.');
    }

    return $csv;
}

function backupCsvPathFromRequest(array $file, string $pastedCsv): string {
    if (!empty($file['name']) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        return uploadedBackupCsvPath($file);
    }

    return pastedBackupCsvPath($pastedCsv);
}

function parseBackupSections(string $csvPath): array {
    $handle = fopen($csvPath, 'r');
    if ($handle === false) {
        throw new RuntimeException('The backup file could not be read.');
    }

    $sections = [];
    $current = null;
    $header = null;
    while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
        if (!$row || count(array_filter($row, static fn($value) => trim((string)$value) !== '')) === 0) {
            continue;
        }
        if (($row[0] ?? '') === 'SECTION') {
            $current = (string)($row[1] ?? '');
            $sections[$current] = [];
            $header = null;
            continue;
        }
        if ($current === null) {
            continue;
        }
        if ($header === null) {
            $header = array_map(static fn($value) => strtolower(trim((string)$value)), $row);
            continue;
        }
        $item = [];
        foreach ($header as $index => $column) {
            $item[$column] = $row[$index] ?? null;
        }
        $sections[$current][] = $item;
    }
    fclose($handle);

    return $sections;
}

function sectionRows(array $sections, string $label, array $aliases = []): array {
    foreach (array_merge([$label], $aliases) as $sectionLabel) {
        if (isset($sections[$sectionLabel])) {
            return $sections[$sectionLabel];
        }
    }

    return [];
}

function restoreParticipantRoster(PDO $pdo, array $rows, string $rosterPassword): int {
    $hash = password_hash($rosterPassword, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position, bio, location, timezone, profile_image_path, force_password_change, is_suspended, suspension_reason, suspended_at, suspended_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), role = VALUES(role), position = VALUES(position), bio = VALUES(bio), location = VALUES(location), timezone = VALUES(timezone), profile_image_path = VALUES(profile_image_path), force_password_change = VALUES(force_password_change), is_suspended = VALUES(is_suspended), suspension_reason = VALUES(suspension_reason), suspended_at = VALUES(suspended_at), suspended_by_name = VALUES(suspended_by_name)');
    $count = 0;
    foreach ($rows as $row) {
        $email = trim((string)($row['email'] ?? ''));
        $name = trim((string)($row['full_name'] ?? ''));
        if ($email === '' || $name === '') {
            continue;
        }
        $role = in_array(($row['role'] ?? 'student'), ['student', 'red_team', 'admin'], true) ? $row['role'] : 'student';
        $forcePasswordChange = in_array(strtolower((string)($row['force_password_change'] ?? 'yes')), ['1', 'yes', 'true'], true) ? 1 : 0;
        $isSuspended = in_array(strtolower((string)($row['is_suspended'] ?? 'no')), ['1', 'yes', 'true'], true) ? 1 : 0;
        $positionName = trim((string)($row['position'] ?? 'Participant'));
        if ($positionName !== '') { restorePositionCatalog($pdo, [['name' => $positionName]]); }
        $stmt->execute([$name, $email, $hash, $role, (string)($row['position'] ?? 'Participant'), $row['bio'] ?? null, $row['location'] ?? null, $row['timezone'] ?? null, safeStoredResourcePath($row['profile_image_path'] ?? null), $forcePasswordChange, $isSuspended, $row['suspension_reason'] ?? null, $row['suspended_at'] ?? null, $row['suspended_by_name'] ?? null]);
        $count++;
    }
    return $count;
}

function restoreNews(PDO $pdo, array $rows): int {
    $pdo->exec('DELETE FROM news_reads');
    $pdo->exec('DELETE FROM report_news_links');
    $pdo->exec('DELETE FROM news_items');
    $stmt = $pdo->prepare('INSERT INTO news_items (headline, body, release_day, source_date, image_path, media_id) VALUES (?, ?, ?, ?, ?, ?)');
    $count = 0;
    foreach ($rows as $row) {
        if (trim((string)($row['headline'] ?? '')) === '') {
            continue;
        }
        $stmt->execute([$row['headline'], $row['body'] ?? '', max(1, min(5, (int)($row['release_day'] ?? 1))), $row['source_date'] ?: null, safeStoredResourcePath($row['image_path'] ?? null), !empty($row['media_id']) ? (int)$row['media_id'] : null]);
        $count++;
    }
    return $count;
}

function restoreInjects(PDO $pdo, array $rows): int {
    $pdo->exec('DELETE FROM incident_reads');
    $pdo->exec('DELETE FROM report_inject_links');
    $pdo->exec('DELETE FROM map_injects');
    $stmt = $pdo->prepare('INSERT INTO map_injects (title, description, location, latitude, longitude, release_day, image_path) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $count = 0;
    foreach ($rows as $row) {
        if (trim((string)($row['title'] ?? '')) === '') {
            continue;
        }
        $stmt->execute([
            $row['title'],
            $row['description'] ?? '',
            $row['location'] ?? ($row['address'] ?? ''),
            ...normalizeCoordinatePair($row['latitude'] ?? null, $row['longitude'] ?? null),
            max(1, min(5, (int)($row['release_day'] ?? 1))),
            safeStoredResourcePath($row['image_path'] ?? null),
        ]);
        $count++;
    }
    return $count;
}

function restoreDeadlines(PDO $pdo, array $rows): int {
    $pdo->exec('DELETE FROM submission_deadlines');
    $stmt = $pdo->prepare('INSERT INTO submission_deadlines (title, due_day, due_time, is_active) VALUES (?, ?, ?, ?)');
    $count = 0;
    foreach ($rows as $row) {
        if (trim((string)($row['title'] ?? '')) === '') {
            continue;
        }
        $stmt->execute([$row['title'], max(1, min(5, (int)($row['due_day'] ?? 1))), $row['due_time'] ?: null, in_array(strtolower((string)($row['is_active'] ?? 'yes')), ['1', 'yes', 'true'], true) ? 1 : 0]);
        $count++;
    }
    return $count;
}

function restoreRoleSectorOverrides(PDO $pdo, array $rows): int {
    $pdo->exec('DELETE FROM role_sector_overrides');
    $stmt = $pdo->prepare('INSERT INTO role_sector_overrides (position, sector_channel, updated_by_name) VALUES (?, ?, ?)');
    $count = 0;
    foreach ($rows as $row) {
        $position = (string)($row['position'] ?? '');
        $sector = (string)($row['sector_channel'] ?? '');
        if (!in_array($position, $pdo->query('SELECT name FROM simulation_positions')->fetchAll(PDO::FETCH_COLUMN), true) || !array_key_exists($sector, CHAT_CHANNELS)) {
            continue;
        }
        $stmt->execute([$position, $sector, $row['updated_by_name'] ?? 'Backup Restore']);
        $count++;
    }
    return $count;
}

function restoreTimeline(PDO $pdo, array $rows): int {
    $pdo->exec('DELETE FROM timeline_events');
    $stmt = $pdo->prepare('INSERT INTO timeline_events (title, description) VALUES (?, ?)');
    $count = 0;
    foreach ($rows as $row) {
        if (trim((string)($row['title'] ?? '')) === '') {
            continue;
        }
        $stmt->execute([$row['title'], $row['description'] ?? '']);
        $count++;
    }
    return $count;
}

function restoreScenarioTemplates(PDO $pdo, array $rows): int {
    $pdo->exec('DELETE FROM scenario_templates');
    $stmt = $pdo->prepare('INSERT INTO scenario_templates (name, description, package_json, created_by_name) VALUES (?, ?, ?, ?)');
    $count = 0;
    foreach ($rows as $row) {
        if (trim((string)($row['name'] ?? '')) === '' || trim((string)($row['package_json'] ?? '')) === '') {
            continue;
        }
        $stmt->execute([$row['name'], $row['description'] ?? null, $row['package_json'], $row['created_by_name'] ?? null]);
        $count++;
    }
    return $count;
}

function restoreObserverNotes(PDO $pdo, array $rows): int {
    $pdo->exec('DELETE FROM observer_notes');
    $stmt = $pdo->prepare('INSERT INTO observer_notes (target_type, target_id, target_label, simulation_day, note, created_by_name) VALUES (?, ?, ?, ?, ?, ?)');
    $count = 0;
    foreach ($rows as $row) {
        if (trim((string)($row['note'] ?? '')) === '') {
            continue;
        }
        $stmt->execute([$row['target_type'] ?? 'general', (int)($row['target_id'] ?? 0) ?: null, $row['target_label'] ?? null, (int)($row['simulation_day'] ?? 0) ?: null, $row['note'], $row['created_by_name'] ?? null]);
        $count++;
    }
    return $count;
}

function placeholders(array $values): string {
    return implode(',', array_fill(0, count($values), '?'));
}

function deleteWhereIn(PDO $pdo, string $sqlPrefix, array $ids): void {
    if (!$ids) {
        return;
    }
    $stmt = $pdo->prepare($sqlPrefix . ' (' . placeholders($ids) . ')');
    $stmt->execute($ids);
}

function removeStoredProfilePicturesForUsers(PDO $pdo, array $userIds): void {
    if (!$userIds) {
        return;
    }

    $stmt = $pdo->prepare('SELECT profile_image_path FROM users WHERE id IN (' . placeholders($userIds) . ') AND profile_image_path IS NOT NULL AND profile_image_path <> ""');
    $stmt->execute($userIds);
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

function removeNonAdminAccounts(PDO $pdo): int {
    $users = $pdo->query("SELECT id, full_name FROM users WHERE role <> 'admin'")->fetchAll();
    if (!$users) {
        return 0;
    }

    $userIds = array_map(static fn($row) => (int)$row['id'], $users);
    $names = array_values(array_filter(array_map(static fn($row) => (string)$row['full_name'], $users)));
    removeStoredProfilePicturesForUsers($pdo, $userIds);

    $reportIds = [];
    if ($names) {
        $stmt = $pdo->prepare('SELECT id FROM reports WHERE user_id IN (' . placeholders($userIds) . ') OR submitted_by_name IN (' . placeholders($names) . ')');
        $stmt->execute(array_merge($userIds, $names));
    } else {
        $stmt = $pdo->prepare('SELECT id FROM reports WHERE user_id IN (' . placeholders($userIds) . ')');
        $stmt->execute($userIds);
    }
    $reportIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    deleteWhereIn($pdo, 'DELETE FROM report_news_links WHERE report_id IN', $reportIds);
    deleteWhereIn($pdo, 'DELETE FROM report_inject_links WHERE report_id IN', $reportIds);
    deleteWhereIn($pdo, 'DELETE FROM report_feedback WHERE report_id IN', $reportIds);
    deleteWhereIn($pdo, 'DELETE FROM report_versions WHERE report_id IN', $reportIds);
    deleteWhereIn($pdo, 'DELETE FROM report_rubric_scores WHERE report_id IN', $reportIds);
    deleteWhereIn($pdo, 'DELETE FROM report_rubric_score_items WHERE report_id IN', $reportIds);
    deleteWhereIn($pdo, 'DELETE FROM reports WHERE id IN', $reportIds);

    deleteWhereIn($pdo, 'DELETE FROM report_rubric_scores WHERE reviewer_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM report_rubric_score_items WHERE reviewer_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM news_reads WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM incident_reads WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM student_task_events WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM point_events WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM notifications WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM private_messages WHERE sender_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM private_messages WHERE recipient_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM chat_messages WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM news_comments WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM student_reflections WHERE user_id IN', $userIds);
    deleteWhereIn($pdo, 'DELETE FROM broadcast_messages WHERE sender_id IN', $userIds);
    deleteWhereIn($pdo, "DELETE FROM observer_notes WHERE target_type = 'student' AND target_id IN", $userIds);

    $stmt = $pdo->prepare('UPDATE reports SET assigned_reviewer_id = NULL, assigned_reviewer_name = NULL WHERE assigned_reviewer_id IN (' . placeholders($userIds) . ')');
    $stmt->execute($userIds);
    $stmt = $pdo->prepare('UPDATE role_sector_overrides SET updated_by_user_id = NULL WHERE updated_by_user_id IN (' . placeholders($userIds) . ')');
    $stmt->execute($userIds);
    $stmt = $pdo->prepare('UPDATE map_injects SET cleared_by_user_id = NULL WHERE cleared_by_user_id IN (' . placeholders($userIds) . ')');
    $stmt->execute($userIds);
    $stmt = $pdo->prepare('UPDATE media_library SET uploaded_by_user_id = NULL WHERE uploaded_by_user_id IN (' . placeholders($userIds) . ')');
    $stmt->execute($userIds);
    $stmt = $pdo->prepare('UPDATE observer_notes SET created_by_user_id = NULL WHERE created_by_user_id IN (' . placeholders($userIds) . ')');
    $stmt->execute($userIds);
    $stmt = $pdo->prepare('UPDATE scenario_templates SET created_by_user_id = NULL WHERE created_by_user_id IN (' . placeholders($userIds) . ')');
    $stmt->execute($userIds);
    $stmt = $pdo->prepare('UPDATE exercise_archives SET created_by_user_id = NULL WHERE created_by_user_id IN (' . placeholders($userIds) . ')');
    $stmt->execute($userIds);

    deleteWhereIn($pdo, 'DELETE FROM users WHERE id IN', $userIds);

    return count($userIds);
}

$nonAdminAccountCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role <> 'admin'")->fetchColumn();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = (string)($_POST['backup_action'] ?? 'restore');

    if ($action === 'purge_non_admin_accounts') {
        $confirmed = !empty($_POST['purge_confirmed']);
        $confirmationText = trim((string)($_POST['purge_confirmation_text'] ?? ''));
        if (!$confirmed || $confirmationText !== 'REMOVE NON-ADMIN ACCOUNTS') {
            $message = 'Check the confirmation box and type REMOVE NON-ADMIN ACCOUNTS exactly.';
            $messageClass = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $removed = removeNonAdminAccounts($pdo);
                $pdo->commit();
                bumpChangeScopes(['g']);
                logActivity($pdo, 'simulation_reset', 'Non-admin accounts removed', $removed . ' student/red-team account' . ($removed === 1 ? '' : 's') . ' removed before roster restore.', $user, 'public/backup_restore.php');
                $message = $removed . ' non-admin account' . ($removed === 1 ? '' : 's') . ' removed. Administrator accounts were preserved.';
                $nonAdminAccountCount = 0;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = 'Account cleanup failed: ' . $e->getMessage();
                $messageClass = 'error';
            }
        }
    } else {
        $confirmed = !empty($_POST['restore_confirmed']);
        $selected = array_values(array_filter((array)($_POST['restore_options'] ?? []), static fn($option) => in_array($option, ['participant_roster', 'news_release_schedule', 'injects', 'submission_deadlines', 'simulation_positions', 'role_sector_overrides', 'timeline', 'scenario_templates', 'observer_notes'], true)));

        if (!$confirmed || !$selected) {
            $message = 'Select at least one restore option and check the confirmation box.';
            $messageClass = 'error';
        } else {
            try {
                $csvPath = backupCsvPathFromRequest($_FILES['backup_file'] ?? [], (string)($_POST['backup_csv_text'] ?? ''));
                $sections = parseBackupSections($csvPath);
                $rosterPassword = (string)($_POST['roster_password'] ?? '');
                if (in_array('participant_roster', $selected, true) && strlen($rosterPassword) < 12) {
                    throw new RuntimeException('Provide a temporary password with at least 12 characters when restoring the roster.');
                }
                $restored = [];
                $pdo->beginTransaction();
                if (in_array('simulation_positions', $selected, true)) {
                    $restored[] = restorePositionCatalog($pdo, sectionRows($sections, 'Simulation Positions')) . ' positions';
                }
                if (in_array('participant_roster', $selected, true)) {
                    $restored[] = restoreParticipantRoster($pdo, sectionRows($sections, 'Participant Roster'), $rosterPassword) . ' roster records';
                }
                if (in_array('news_release_schedule', $selected, true)) {
                    $restored[] = restoreNews($pdo, sectionRows($sections, 'News Release Schedule')) . ' news articles';
                }
                if (in_array('injects', $selected, true)) {
                    $restored[] = restoreInjects($pdo, sectionRows($sections, 'Map Incidents', ['Map Injects'])) . ' map incidents';
                }
                if (in_array('submission_deadlines', $selected, true)) {
                    $restored[] = restoreDeadlines($pdo, sectionRows($sections, 'Submission Deadlines')) . ' deadlines';
                }
                if (in_array('role_sector_overrides', $selected, true)) {
                    $restored[] = restoreRoleSectorOverrides($pdo, sectionRows($sections, 'Role Sector Calibration')) . ' sector overrides';
                }
                if (in_array('timeline', $selected, true)) {
                    $restored[] = restoreTimeline($pdo, sectionRows($sections, 'Timeline')) . ' timeline events';
                }
                if (in_array('scenario_templates', $selected, true)) {
                    $restored[] = restoreScenarioTemplates($pdo, sectionRows($sections, 'Scenario Templates')) . ' scenario templates';
                }
                if (in_array('observer_notes', $selected, true)) {
                    $restored[] = restoreObserverNotes($pdo, sectionRows($sections, 'Instructor Observer Notes')) . ' observer notes';
                }
                $pdo->commit();
                bumpChangeScopes(['g']);
                logActivity($pdo, 'backup_restored', 'Backup restore completed', implode('; ', $restored), $user, 'public/backup_restore.php');
                $message = 'Restore completed: ' . implode(', ', $restored) . '.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = 'Restore failed: ' . $e->getMessage();
                $messageClass = 'error';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Backup / Restore</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Backup / Restore</h1>
      <p>Instructor safety tools for setup and exercise records</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2>Download Backup</h2>
        </div>
        <p class="form-note">Download the ZIP backup to include the complete debrief CSV and the media library image files.</p>
        <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?format=zip')) ?>">Download Full Backup ZIP</a>
        <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?format=media_zip')) ?>">Download Media Library ZIP</a>
        <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=all')) ?>">Download Full Backup CSV</a>
      </article>
      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Restore From Backup</h2>
        </div>
        <form method="post" enctype="multipart/form-data">
          <?= csrfField() ?>
          <input type="hidden" name="backup_action" value="restore">
          <label>Backup CSV or ZIP</label>
          <input type="file" name="backup_file">
          <label>Or paste full backup CSV contents</label>
          <textarea name="backup_csv_text" rows="8" placeholder="Paste the full backup CSV here if your browser will not select the file."></textarea>
          <div class="reset-option-grid">
            <?php foreach ($restoreOptions as $option => $label): ?>
              <label class="checkbox-row reset-option">
                <input type="checkbox" name="restore_options[]" value="<?= htmlspecialchars($option) ?>">
                <span><?= htmlspecialchars($label) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
                    <label>Temporary password for restored roster accounts</label>
                    <input type="password" name="roster_password" minlength="12">
          <label class="checkbox-row reset-option">
            <input type="checkbox" name="restore_confirmed" value="1" required>
            <span>I understand selected setup records may be replaced or updated from this backup.</span>
          </label>
          <button type="submit">Restore Selected Data</button>
        </form>
      </article>
    </section>
    <section class="card danger-zone">
      <h2>Remove Non-Admin Accounts</h2>
      <p>Use this before restoring a new roster when you need to clear existing student and red-team accounts. Administrator accounts are preserved.</p>
      <p class="form-note">This will remove <?= (int)$nonAdminAccountCount ?> non-admin account<?= $nonAdminAccountCount === 1 ? '' : 's' ?> and clean up their reports, messages, comments, engagement, read status, reflections, notifications, and profile pictures.</p>
      <form method="post" onsubmit="return confirm('Remove all non-admin accounts? Administrator accounts will be preserved.');">
        <?= csrfField() ?>
        <input type="hidden" name="backup_action" value="purge_non_admin_accounts">
        <label class="checkbox-row reset-option">
          <input type="checkbox" name="purge_confirmed" value="1" required>
          <span>I understand this permanently removes student and red-team accounts while keeping administrators.</span>
        </label>
        <label>Type REMOVE NON-ADMIN ACCOUNTS to confirm</label>
        <input type="text" name="purge_confirmation_text" required>
        <button type="submit" class="danger-button">Remove Non-Admin Accounts</button>
      </form>
    </section>
  </main>
</body>
</html>
