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

function exportDatasets(): array {
    return [
        'reports' => 'All Reports',
        'report_versions' => 'Report Version History',
        'review_comments' => 'Review Comments',
        'rubric_scores' => 'Rubric Scores',
        'rubric_score_items' => 'Configured Rubric Score Items',
        'rubric_criteria' => 'Rubric Criteria',
        'simulation_positions' => 'Simulation Positions',
        'role_sector_overrides' => 'Role Sector Calibration',
        'teacher_broadcasts' => 'Teacher Broadcasts',
        'chat_log' => 'Chat Log',
        'private_messages' => 'Private Messages',
        'point_events' => 'Engagement Points',
        'engagement_summary' => 'Engagement Summary',
        'timeline' => 'Timeline',
        'injects' => 'Map Incidents',
        'submission_deadlines' => 'Submission Deadlines',
        'scenario_templates' => 'Scenario Templates',
        'observer_notes' => 'Instructor Observer Notes',
        'media_library' => 'Media Library',
        'student_reflections' => 'Student Reflections',
        'audit_log' => 'Audit Log',
        'news_release_schedule' => 'News Release Schedule',
        'news_comments' => 'News Comments',
        'participant_roster' => 'Participant Roster',
    ];
}

function csvBlankRow($handle): void {
    fwrite($handle, "\n");
}

/** Optional participant-group filter for exports: 'student', 'red_team' or null (everyone). */
function exportGroupFilter(): ?string {
    $group = (string)($_GET['group'] ?? '');
    return in_array($group, ['student', 'red_team'], true) ? $group : null;
}

function participantGroupLabel(?string $role): string {
    return ['student' => 'Student', 'red_team' => 'Red Team', 'admin' => 'Instructor'][$role ?? ''] ?? 'Unknown';
}

function rowsForDataset(PDO $pdo, string $dataset): array {
    $group = exportGroupFilter();
    switch ($dataset) {
        case 'reports':
            $stmt = $pdo->prepare('SELECT reports.id, reports.title, reports.body, reports.report_type, reports.platform_feedback, reports.status, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name, users.email AS submitter_email, users.role AS account_role, reports.submitter_role, reports.submitter_position, reports.submitter_sector, reports.collaborated_roles, reports.assigned_reviewer_name, reports.deadline_label, reports.report_day, reports.is_late, reports.updated_at, reports.created_at FROM reports LEFT JOIN users ON users.id = reports.user_id' . ($group ? ' WHERE users.role = ?' : '') . ' ORDER BY reports.created_at ASC');
            $stmt->execute($group ? [$group] : []);
            $rows = [['id', 'title', 'body', 'report_type', 'platform_feedback', 'status', 'status_label', 'submitter_name', 'submitter_email', 'submitter_role', 'submitter_position', 'submitter_sector', 'collaborated_roles', 'linked_news', 'linked_map_incidents', 'assigned_reviewer_name', 'deadline_label', 'report_day', 'is_late', 'updated_at', 'created_at', 'participant_group']];
            foreach ($stmt->fetchAll() as $row) {
                $evidence = reportEvidenceSummary($pdo, (int)$row['id']);
                $rows[] = [
                    $row['id'],
                    $row['title'],
                    $row['body'],
                    $row['report_type'],
                    $row['platform_feedback'],
                    $row['status'],
                    reportStatusLabel((string)$row['status']),
                    $row['submitter_name'],
                    $row['submitter_email'],
                    $row['submitter_role'],
                    $row['submitter_position'],
                    $row['submitter_sector'],
                    $row['collaborated_roles'],
                    implode('; ', array_map(static fn($item) => 'Day ' . (int)$item['release_day'] . ': ' . $item['headline'], $evidence['news'])),
                    implode('; ', array_map(static fn($item) => 'Day ' . (int)$item['release_day'] . ': ' . $item['title'], $evidence['injects'])),
                    $row['assigned_reviewer_name'],
                    $row['deadline_label'],
                    $row['report_day'],
                    (int)$row['is_late'] === 1 ? 'yes' : 'no',
                    $row['updated_at'],
                    $row['created_at'],
                    participantGroupLabel($row['account_role'] ?? null),
                ];
            }
            return $rows;

        case 'report_versions':
            $stmt = $pdo->query('SELECT rv.id, rv.report_id, reports.title AS current_report_title, rv.version_number, rv.title, rv.body, rv.status, rv.collaborated_roles, rv.edited_by_name, rv.created_at FROM report_versions rv LEFT JOIN reports ON reports.id = rv.report_id ORDER BY rv.report_id ASC, rv.version_number ASC');
            return array_merge([['id', 'report_id', 'current_report_title', 'version_number', 'title', 'body', 'status', 'status_label', 'collaborated_roles', 'edited_by_name', 'created_at']], array_map(static function ($row) {
                return [
                    $row['id'],
                    $row['report_id'],
                    $row['current_report_title'],
                    $row['version_number'],
                    $row['title'],
                    $row['body'],
                    $row['status'],
                    reportStatusLabel((string)$row['status']),
                    $row['collaborated_roles'],
                    $row['edited_by_name'],
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));

        case 'review_comments':
            $stmt = $pdo->query('SELECT report_feedback.id, report_feedback.report_id, reports.title AS report_title, reports.status AS report_status, report_feedback.reviewer_name, report_feedback.feedback, report_feedback.created_at FROM report_feedback LEFT JOIN reports ON reports.id = report_feedback.report_id ORDER BY report_feedback.created_at ASC');
            return array_merge([['id', 'report_id', 'report_title', 'report_status', 'report_status_label', 'reviewer_name', 'feedback', 'created_at']], array_map(static function ($row) {
                return [
                    $row['id'],
                    $row['report_id'],
                    $row['report_title'],
                    $row['report_status'],
                    reportStatusLabel((string)$row['report_status']),
                    $row['reviewer_name'],
                    $row['feedback'],
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));

        case 'rubric_scores':
            $stmt = $pdo->query('SELECT rs.id, rs.report_id, reports.title AS report_title, rs.reviewer_name, rs.accuracy, rs.timeliness, rs.collaboration, rs.clarity, rs.evidence_use, ((rs.accuracy + rs.timeliness + rs.collaboration + rs.clarity + rs.evidence_use) / 5) AS average_score, rs.comments, rs.created_at FROM report_rubric_scores rs LEFT JOIN reports ON reports.id = rs.report_id ORDER BY rs.created_at ASC');
            return array_merge([['id', 'report_id', 'report_title', 'reviewer_name', 'accuracy', 'timeliness', 'collaboration', 'clarity', 'evidence_use', 'average_score', 'comments', 'created_at']], array_map(static function ($row) {
                return [
                    $row['id'],
                    $row['report_id'],
                    $row['report_title'],
                    $row['reviewer_name'],
                    $row['accuracy'],
                    $row['timeliness'],
                    $row['collaboration'],
                    $row['clarity'],
                    $row['evidence_use'],
                    $row['average_score'],
                    $row['comments'],
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));

        case 'rubric_score_items':
            $stmt = $pdo->query('SELECT id, report_id, reviewer_name, criterion_label, score, max_score, weight, comments, created_at FROM report_rubric_score_items ORDER BY created_at ASC');
            return array_merge([['id', 'report_id', 'reviewer_name', 'criterion_label', 'score', 'max_score', 'weight', 'comments', 'created_at']], $stmt->fetchAll());

        case 'rubric_criteria':
            $stmt = $pdo->query('SELECT id, label, weight, max_score, display_order, is_active, created_at FROM rubric_criteria ORDER BY display_order ASC, id ASC');
            return array_merge([['id', 'label', 'weight', 'max_score', 'display_order', 'is_active', 'created_at']], $stmt->fetchAll());

        case 'simulation_positions':
            return array_merge([['name', 'is_active']], $pdo->query('SELECT name, is_active FROM simulation_positions ORDER BY name ASC')->fetchAll(PDO::FETCH_NUM));

        case 'role_sector_overrides':
            $stmt = $pdo->query('SELECT position, sector_channel, updated_by_name, updated_at FROM role_sector_overrides ORDER BY position ASC');
            return array_merge([['position', 'sector_channel', 'sector_label', 'updated_by_name', 'updated_at']], array_map(static function ($row) {
                return [
                    $row['position'],
                    $row['sector_channel'],
                    CHAT_CHANNELS[$row['sector_channel']] ?? $row['sector_channel'],
                    $row['updated_by_name'],
                    $row['updated_at'],
                ];
            }, $stmt->fetchAll()));

        case 'teacher_broadcasts':
            $stmt = $pdo->query('SELECT id, sender_name, audience, subject, body, created_at FROM broadcast_messages ORDER BY created_at ASC');
            return array_merge([['id', 'sender_name', 'audience', 'subject', 'body', 'created_at']], $stmt->fetchAll());

        case 'chat_log':
            $stmt = $pdo->query('SELECT cm.id, cm.sender_name, cm.message, cm.channel, cm.created_at, users.email, users.role, users.position FROM chat_messages cm LEFT JOIN users ON users.id = cm.user_id ORDER BY cm.created_at ASC');
            return array_merge([['id', 'sender_name', 'sender_email', 'sender_role', 'sender_position', 'channel', 'channel_label', 'message', 'created_at']], array_map(static function ($row) {
                return [
                    $row['id'],
                    $row['sender_name'],
                    $row['email'],
                    $row['role'],
                    $row['position'],
                    $row['channel'],
                    CHAT_CHANNELS[$row['channel']] ?? $row['channel'],
                    $row['message'],
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));

        case 'private_messages':
            $stmt = $pdo->query('SELECT pm.id, COALESCE(pm.thread_id, pm.id) AS thread_id, pm.parent_id, sender.full_name AS sender_name, sender.email AS sender_email, recipient.full_name AS recipient_name, recipient.email AS recipient_email, pm.recipient_group, pm.subject, pm.body, pm.is_read, pm.created_at FROM private_messages pm JOIN users sender ON sender.id = pm.sender_id JOIN users recipient ON recipient.id = pm.recipient_id ORDER BY COALESCE(pm.thread_id, pm.id) ASC, pm.created_at ASC');
            return array_merge([['id', 'thread_id', 'parent_id', 'sender_name', 'sender_email', 'recipient_name', 'recipient_email', 'recipient_group', 'subject', 'body', 'is_read', 'created_at']], array_map(static function ($row) {
                return [
                    $row['id'],
                    $row['thread_id'],
                    $row['parent_id'],
                    $row['sender_name'],
                    $row['sender_email'],
                    $row['recipient_name'],
                    $row['recipient_email'],
                    $row['recipient_group'],
                    $row['subject'],
                    $row['body'],
                    $row['is_read'],
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));

        case 'point_events':
            $stmt = $pdo->prepare('SELECT pe.id, pe.user_id, users.full_name, users.email, users.role, users.position, pe.event_type, pe.points, pe.related_id, pe.created_at FROM point_events pe JOIN users ON users.id = pe.user_id' . ($group ? ' WHERE users.role = ?' : '') . ' ORDER BY pe.created_at ASC');
            $stmt->execute($group ? [$group] : []);
            return array_merge([['id', 'user_id', 'full_name', 'email', 'role', 'position', 'event_type', 'points', 'related_id', 'created_at']], array_map(static function ($row) {
                return [
                    $row['id'],
                    $row['user_id'],
                    $row['full_name'],
                    $row['email'],
                    $row['role'],
                    $row['position'],
                    $row['event_type'],
                    $row['points'],
                    $row['related_id'],
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));

        case 'engagement_summary':
            $stmt = $pdo->query("SELECT users.id, users.full_name, users.email, users.role, users.position,
                COALESCE(SUM(CASE WHEN point_events.event_type = 'login' THEN point_events.points ELSE 0 END), 0) AS logins,
                COALESCE(SUM(CASE WHEN point_events.event_type IN ('report_submitted', 'report_updated') THEN point_events.points ELSE 0 END), 0) AS reports,
                COALESCE(SUM(CASE WHEN point_events.event_type = 'chat_message' THEN point_events.points ELSE 0 END), 0) AS chats,
                COALESCE(SUM(CASE WHEN point_events.event_type = 'private_message_sent' THEN point_events.points ELSE 0 END), 0) AS private_messages,
                COALESCE(SUM(point_events.points), 0) AS total_points
                FROM users
                LEFT JOIN point_events ON point_events.user_id = users.id
                WHERE users.role IN ('student', 'red_team')" . ($group ? " AND users.role = " . $pdo->quote($group) : '') . "
                GROUP BY users.id, users.full_name, users.email, users.role, users.position
                ORDER BY total_points DESC, users.full_name ASC");
            return array_merge([['student_name', 'email', 'role', 'assigned_role', 'logins', 'reports', 'chats', 'private_messages', 'total_points']], array_map(static function ($row) {
                return [
                    $row['full_name'],
                    $row['email'],
                    $row['role'],
                    $row['position'],
                    $row['logins'],
                    $row['reports'],
                    $row['chats'],
                    $row['private_messages'],
                    $row['total_points'],
                ];
            }, $stmt->fetchAll()));

        case 'timeline':
            $stmt = $pdo->query('SELECT id, title, description, created_at FROM timeline_events ORDER BY created_at ASC');
            return array_merge([['id', 'title', 'description', 'created_at']], $stmt->fetchAll());

        case 'injects':
            $stmt = $pdo->query('SELECT id, title, description, location, latitude, longitude, release_day, image_path, created_at FROM map_injects ORDER BY release_day ASC, created_at ASC');
            return array_merge([['id', 'title', 'description', 'location', 'latitude', 'longitude', 'release_day', 'image_path', 'created_at']], $stmt->fetchAll());

        case 'submission_deadlines':
            $stmt = $pdo->query('SELECT id, title, due_day, due_time, is_active, created_at FROM submission_deadlines ORDER BY due_day ASC, due_time ASC, title ASC');
            return array_merge([['id', 'title', 'due_day', 'due_time', 'is_active', 'created_at']], array_map(static function ($row) {
                return [
                    $row['id'],
                    $row['title'],
                    $row['due_day'],
                    $row['due_time'],
                    (int)$row['is_active'] === 1 ? 'yes' : 'no',
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));

        case 'scenario_templates':
            $stmt = $pdo->query('SELECT id, name, description, package_json, created_by_name, created_at FROM scenario_templates ORDER BY created_at ASC');
            return array_merge([['id', 'name', 'description', 'package_json', 'created_by_name', 'created_at']], $stmt->fetchAll());

        case 'observer_notes':
            $stmt = $pdo->query('SELECT id, target_type, target_id, target_label, simulation_day, note, created_by_name, created_at FROM observer_notes ORDER BY created_at ASC');
            return array_merge([['id', 'target_type', 'target_id', 'target_label', 'simulation_day', 'note', 'created_by_name', 'created_at']], $stmt->fetchAll());

        case 'media_library':
            $stmt = $pdo->query('SELECT id, title, file_path, alt_text, media_type, uploaded_by_name, created_at FROM media_library ORDER BY created_at ASC');
            return array_merge([['id', 'title', 'file_path', 'alt_text', 'media_type', 'uploaded_by_name', 'created_at']], $stmt->fetchAll());

        case 'student_reflections':
            $stmt = $pdo->prepare('SELECT sr.id, sr.student_name, users.email, users.position, sr.reflection_day, sr.noticed, sr.information_used, sr.would_do_differently, sr.self_assessment, sr.created_at, sr.updated_at, users.role FROM student_reflections sr LEFT JOIN users ON users.id = sr.user_id' . ($group ? ' WHERE users.role = ?' : '') . ' ORDER BY sr.created_at ASC');
            $stmt->execute($group ? [$group] : []);
            return array_merge([['id', 'student_name', 'email', 'position', 'reflection_day', 'noticed', 'information_used', 'would_do_differently', 'self_assessment', 'created_at', 'updated_at', 'participant_group']], array_map(static function ($row) {
                $row['role'] = participantGroupLabel($row['role'] ?? null);
                return array_values($row);
            }, $stmt->fetchAll()));

        case 'audit_log':
            $stmt = $pdo->query('SELECT id, event_type, title, body, actor_name, actor_role, related_url, previous_hash, entry_hash, created_at FROM audit_log ORDER BY id ASC');
            return array_merge([['id', 'event_type', 'title', 'body', 'actor_name', 'actor_role', 'related_url', 'previous_hash', 'entry_hash', 'created_at']], $stmt->fetchAll());

        case 'news_release_schedule':
            $currentDay = getCurrentSimulationDay($pdo);
            $stmt = $pdo->query('SELECT id, headline, body, release_day, source_date, image_path, media_id, published_at FROM news_items ORDER BY release_day ASC, COALESCE(source_date, DATE(published_at)) ASC, published_at ASC');
            $rows = [['id', 'headline', 'body', 'release_day', 'released_by_current_day', 'source_date', 'image_path', 'media_id', 'published_at']];
            foreach ($stmt->fetchAll() as $row) {
                $rows[] = [
                    $row['id'],
                    $row['headline'],
                    $row['body'],
                    $row['release_day'],
                    (int)$row['release_day'] <= $currentDay ? 'yes' : 'no',
                    $row['source_date'],
                    $row['image_path'],
                    $row['media_id'],
                    $row['published_at'],
                ];
            }
            return $rows;

        case 'news_comments':
            $stmt = $pdo->query('SELECT nc.id, ni.headline, ni.release_day, nc.author_name, users.email, nc.author_role, nc.comment_text, nc.created_at FROM news_comments nc JOIN news_items ni ON ni.id = nc.news_item_id LEFT JOIN users ON users.id = nc.user_id ORDER BY ni.release_day ASC, ni.headline ASC, nc.created_at ASC');
            return array_merge([['id', 'news_headline', 'release_day', 'author_name', 'author_email', 'author_role', 'comment_text', 'created_at']], $stmt->fetchAll());

        case 'participant_roster':
            $stmt = $pdo->query('SELECT id, full_name, email, role, position, bio, location, timezone, profile_image_path, force_password_change, is_suspended, suspension_reason, suspended_at, suspended_by_name, created_at FROM users ORDER BY full_name ASC');
            return array_merge([['id', 'full_name', 'email', 'role', 'role_label', 'position', 'bio', 'location', 'timezone', 'profile_image_path', 'force_password_change', 'is_suspended', 'suspension_reason', 'suspended_at', 'suspended_by_name', 'created_at']], array_map(static function ($row) {
                $roleLabels = ['student' => 'Student', 'red_team' => 'Red Team', 'admin' => 'Administrator'];
                return [
                    $row['id'],
                    $row['full_name'],
                    $row['email'],
                    $row['role'],
                    $roleLabels[$row['role']] ?? $row['role'],
                    $row['position'],
                    $row['bio'],
                    $row['location'],
                    $row['timezone'],
                    $row['profile_image_path'],
                    (int)$row['force_password_change'] === 1 ? 'yes' : 'no',
                    (int)$row['is_suspended'] === 1 ? 'yes' : 'no',
                    $row['suspension_reason'],
                    $row['suspended_at'],
                    $row['suspended_by_name'],
                    $row['created_at'],
                ];
            }, $stmt->fetchAll()));
    }

    return [];
}

function writeDatasetCsv(PDO $pdo, string $dataset, $handle): void {
    $datasets = exportDatasets();
    if ($dataset === 'all') {
        csvRow($handle, ['Simulation Debrief Export']);
        csvRow($handle, ['exported_at', date('c')]);
        csvRow($handle, ['simulation_state', simulationStateLabel(getSimulationState($pdo))]);
        csvRow($handle, ['simulation_day', getCurrentSimulationDay($pdo)]);
        csvBlankRow($handle);

        foreach ($datasets as $key => $label) {
            csvRow($handle, ['SECTION', $label]);
            foreach (rowsForDataset($pdo, $key) as $row) {
                csvRow($handle, $row);
            }
            csvBlankRow($handle);
        }
    } else {
        foreach (rowsForDataset($pdo, $dataset) as $row) {
            csvRow($handle, $row);
        }
    }
}

function csvExportString(PDO $pdo, string $dataset): string {
    $handle = fopen('php://temp', 'w+');
    if ($handle === false) {
        throw new RuntimeException('The CSV export could not be prepared.');
    }
    writeDatasetCsv($pdo, $dataset, $handle);
    rewind($handle);
    $contents = stream_get_contents($handle);
    fclose($handle);
    if ($contents === false) {
        throw new RuntimeException('The CSV export could not be read.');
    }

    return $contents;
}

function streamCsv(PDO $pdo, string $dataset): void {
    $datasets = exportDatasets();
    if ($dataset !== 'all' && !isset($datasets[$dataset])) {
        http_response_code(404);
        echo 'Unknown export dataset.';
        exit;
    }

    $timestamp = date('Ymd_His');
    $groupSuffix = exportGroupFilter() ? '_' . exportGroupFilter() : '';
    $filename = $dataset === 'all' ? "simulation_debrief{$groupSuffix}_{$timestamp}.csv" : $dataset . $groupSuffix . "_{$timestamp}.csv";
    streamCsvHeaders($filename);

    $handle = fopen('php://output', 'w');
    writeDatasetCsv($pdo, $dataset, $handle);
    fclose($handle);
    exit;
}

function addUploadDirectoryToZip(ZipArchive $zip, string $relativeDir, string $zipDir): int {
    $mediaDir = dirname(__DIR__) . '/' . trim($relativeDir, '/');
    $added = 0;

    if (!is_dir($mediaDir)) {
        $zip->addEmptyDir($zipDir);
        return 0;
    }

    $basePath = realpath($mediaDir);
    if ($basePath === false) {
        $zip->addEmptyDir($zipDir);
        return 0;
    }

    $zip->addEmptyDir($zipDir);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($basePath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        $path = $item->getPathname();
        $realPath = realpath($path);
        if ($realPath === false || strpos($realPath, $basePath . DIRECTORY_SEPARATOR) !== 0) {
            continue;
        }

        $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', substr($realPath, strlen($basePath) + 1));
        if ($relativePath === '' || strpos($relativePath, '..') !== false) {
            continue;
        }

        $zipPath = rtrim($zipDir, '/') . '/' . $relativePath;
        if ($item->isDir()) {
            $zip->addEmptyDir($zipPath);
            continue;
        }

        if ($item->isFile() && $zip->addFile($realPath, $zipPath)) {
            $added++;
        }
    }

    return $added;
}

function addMediaLibraryToZip(ZipArchive $zip): int {
    return addUploadDirectoryToZip($zip, 'assets/uploads/media-library', 'media-library');
}

function addProfilePicturesToZip(ZipArchive $zip): int {
    return addUploadDirectoryToZip($zip, 'assets/uploads/profile-pictures', 'profile-pictures');
}

function streamFullBackupZip(PDO $pdo): void {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        echo 'ZIP backup requires the PHP ZipArchive extension to be enabled on the server.';
        exit;
    }

    $timestamp = date('Ymd_His');
    $filename = "simulation_full_backup_{$timestamp}.zip";
    $zipPath = tempnam(sys_get_temp_dir(), 'sim_backup_');
    if ($zipPath === false) {
        http_response_code(500);
        echo 'The backup ZIP could not be prepared.';
        exit;
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($zipPath);
        http_response_code(500);
        echo 'The backup ZIP could not be opened.';
        exit;
    }

    $zip->addFromString("simulation_debrief_{$timestamp}.csv", csvExportString($pdo, 'all'));
    $mediaCount = addMediaLibraryToZip($zip);
    $profilePictureCount = addProfilePicturesToZip($zip);
    $zip->addFromString('backup_manifest.json', json_encode([
        'exported_at' => date('c'),
        'simulation_state' => simulationStateLabel(getSimulationState($pdo)),
        'simulation_day' => getCurrentSimulationDay($pdo),
        'debrief_csv' => "simulation_debrief_{$timestamp}.csv",
        'media_library_folder' => 'media-library/',
        'media_file_count' => $mediaCount,
        'profile_pictures_folder' => 'profile-pictures/',
        'profile_picture_file_count' => $profilePictureCount,
    ], JSON_PRETTY_PRINT));
    $zip->close();
    logActivity($pdo, 'backup_downloaded', 'Full backup ZIP downloaded', 'Includes debrief CSV and media library files.', null, 'public/debrief_export.php');

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    $zipSize = filesize($zipPath);
    if ($zipSize !== false) {
        header('Content-Length: ' . $zipSize);
    }
    readfile($zipPath);
    @unlink($zipPath);
    exit;
}

function streamMediaLibraryZip(PDO $pdo): void {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        echo 'Media library ZIP backup requires the PHP ZipArchive extension to be enabled on the server.';
        exit;
    }

    $timestamp = date('Ymd_His');
    $filename = "media_library_backup_{$timestamp}.zip";
    $zipPath = tempnam(sys_get_temp_dir(), 'media_backup_');
    if ($zipPath === false) {
        http_response_code(500);
        echo 'The media library ZIP could not be prepared.';
        exit;
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($zipPath);
        http_response_code(500);
        echo 'The media library ZIP could not be opened.';
        exit;
    }

    $mediaCount = addMediaLibraryToZip($zip);
    $zip->addFromString('media_library.csv', csvExportString($pdo, 'media_library'));
    $zip->addFromString('backup_manifest.json', json_encode([
        'exported_at' => date('c'),
        'media_library_folder' => 'media-library/',
        'media_library_csv' => 'media_library.csv',
        'media_file_count' => $mediaCount,
    ], JSON_PRETTY_PRINT));
    $zip->close();
    logActivity($pdo, 'backup_downloaded', 'Media library backup ZIP downloaded', 'Includes media library files and media CSV.', null, 'public/debrief_export.php');

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    $zipSize = filesize($zipPath);
    if ($zipSize !== false) {
        header('Content-Length: ' . $zipSize);
    }
    readfile($zipPath);
    @unlink($zipPath);
    exit;
}

$format = (string)($_GET['format'] ?? '');
if ($format === 'zip') {
    streamFullBackupZip($pdo);
}
if ($format === 'media_zip') {
    streamMediaLibraryZip($pdo);
}

$dataset = $_GET['dataset'] ?? '';
if ($dataset !== '') {
    streamCsv($pdo, $dataset);
}

$datasets = exportDatasets();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Debrief Export</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Debrief Export</h1>
      <p><?= htmlspecialchars(simulationStateLabel(getSimulationState($pdo))) ?> · Day <?= (int)getCurrentSimulationDay($pdo) ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="card">
      <h2>Complete Debrief</h2>
      <p class="form-note">Exports reports, report versions, review comments, rubric scores, rubric configuration, role/sector calibration, teacher broadcasts, chat, private messages, engagement, timeline, map incidents, media library, student reflections, audit log, scenario templates, observer notes, news schedule, and roster.</p>
      <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=all')) ?>">Download Complete Debrief CSV</a>
      <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?format=zip')) ?>">Download Full Backup ZIP</a>
      <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?format=media_zip')) ?>">Download Media Library ZIP</a>
    </section>

    <form method="get" class="card" aria-labelledby="group-export-heading">
      <h2 id="group-export-heading">Export by participant group</h2>
      <p class="form-note">Red team reflections, AARs and points are included in every export. Use this to report on red team members separately (or students only).</p>
      <label for="group-dataset">Dataset</label>
      <select id="group-dataset" name="dataset">
        <?php foreach (['reports' => 'Reports (incident reports and AARs)', 'student_reflections' => 'Daily reflections', 'engagement_summary' => 'Engagement summary', 'point_events' => 'Engagement points', 'all' => 'Complete debrief'] as $key => $label): ?>
          <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
        <?php endforeach; ?>
      </select>
      <label for="group-filter">Participant group</label>
      <select id="group-filter" name="group">
        <option value="">Everyone</option>
        <option value="red_team">Red team only</option>
        <option value="student">Students only</option>
      </select>
      <button type="submit">Download CSV</button>
    </form>

    <section class="grid">
      <?php foreach ($datasets as $key => $label): ?>
        <article class="card">
          <h3><?= htmlspecialchars($label) ?></h3>
          <p class="form-note">CSV export for <?= htmlspecialchars(strtolower($label)) ?>.</p>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=' . urlencode($key))) ?>">Download CSV</a>
        </article>
      <?php endforeach; ?>
    </section>
  </main>
</body>
</html>
