<?php
require_once __DIR__ . '/positions.php';
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/autosave.php';
require_once __DIR__ . '/incidents.php';
require_once __DIR__ . '/chat.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/people.php';
require_once __DIR__ . '/points.php';
require_once __DIR__ . '/changes.php';
function getDb() {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    ensureDatabaseSchema($pdo);

    return $pdo;
}

function ensureDatabaseSchema(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    // The full check below runs ~70 INFORMATION_SCHEMA queries. Skip it when the
    // schema code has not changed since the last successful run.
    $schemaVersion = schemaCodeVersion();
    try {
        $stmt = $pdo->query("SELECT setting_value FROM simulation_settings WHERE setting_key = 'schema_version' LIMIT 1");
        if ($stmt && (string)$stmt->fetchColumn() === $schemaVersion) {
            $checked = true;
            return;
        }
    } catch (Throwable $e) {
        // Fresh install or missing table: fall through to the full check.
    }

    addColumnIfMissing($pdo, 'reports', 'user_id', 'INT NULL');
    addColumnIfMissing($pdo, 'reports', 'report_type', "VARCHAR(30) NOT NULL DEFAULT 'incident'");
    addColumnIfMissing($pdo, 'reports', 'submitted_by_name', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'reports', 'collaborated_roles', 'TEXT NULL');
    addColumnIfMissing($pdo, 'reports', 'submitter_role', 'VARCHAR(100) NULL');
    addColumnIfMissing($pdo, 'reports', 'submitter_position', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'reports', 'submitter_sector', 'VARCHAR(100) NULL');
    addColumnIfMissing($pdo, 'reports', 'deadline_id', 'INT NULL');
    addColumnIfMissing($pdo, 'reports', 'deadline_label', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'reports', 'report_day', 'INT NULL');
    addColumnIfMissing($pdo, 'reports', 'is_late', 'TINYINT(1) NOT NULL DEFAULT 0');
    addColumnIfMissing($pdo, 'reports', 'updated_at', 'DATETIME NULL');
    addColumnIfMissing($pdo, 'reports', 'assigned_reviewer_id', 'INT NULL');
    addColumnIfMissing($pdo, 'reports', 'assigned_reviewer_name', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'reports', 'platform_feedback', 'TEXT NULL');
    addColumnIfMissing($pdo, 'users', 'force_password_change', 'TINYINT(1) NOT NULL DEFAULT 0');
    addColumnIfMissing($pdo, 'users', 'last_seen_at', 'DATETIME NULL');
    addColumnIfMissing($pdo, 'users', 'is_suspended', 'TINYINT(1) NOT NULL DEFAULT 0');
    addColumnIfMissing($pdo, 'users', 'suspension_reason', 'TEXT NULL');
    addColumnIfMissing($pdo, 'users', 'suspended_at', 'DATETIME NULL');
    addColumnIfMissing($pdo, 'users', 'suspended_by_user_id', 'INT NULL');
    addColumnIfMissing($pdo, 'users', 'suspended_by_name', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'users', 'profile_image_path', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'chat_messages', 'user_id', 'INT NULL');
    addColumnIfMissing($pdo, 'chat_messages', 'channel', "VARCHAR(50) NOT NULL DEFAULT 'all'");
    addColumnIfMissing($pdo, 'news_items', 'release_day', 'INT NOT NULL DEFAULT 1');
    addColumnIfMissing($pdo, 'news_items', 'source_date', 'DATE NULL');
    addColumnIfMissing($pdo, 'news_items', 'image_path', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'news_items', 'media_id', 'INT NULL');
    addColumnIfMissing($pdo, 'map_injects', 'latitude', 'DECIMAL(10,7) NULL');
    addColumnIfMissing($pdo, 'map_injects', 'longitude', 'DECIMAL(10,7) NULL');
    addColumnIfMissing($pdo, 'map_injects', 'image_path', 'VARCHAR(255) NULL');
    addColumnIfMissing($pdo, 'map_injects', 'media_id', 'INT NULL');
    addColumnIfMissing($pdo, 'map_injects', 'release_day', 'INT NOT NULL DEFAULT 1');
    addColumnIfMissing($pdo, 'map_injects', 'is_cleared', 'TINYINT(1) NOT NULL DEFAULT 0');
    addColumnIfMissing($pdo, 'map_injects', 'cleared_at', 'DATETIME NULL');
    addColumnIfMissing($pdo, 'map_injects', 'cleared_by_user_id', 'INT NULL');
    addColumnIfMissing($pdo, 'map_injects', 'cleared_by_name', 'VARCHAR(255) NULL');
    $pdo->exec('CREATE TABLE IF NOT EXISTS simulation_settings (
        setting_key VARCHAR(100) PRIMARY KEY,
        setting_value VARCHAR(255) NOT NULL
    )');
    $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('current_day', '1')");
    $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('simulation_state', 'not_started')");
    $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('student_engagement_dashboard_enabled', '1')");
    $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('student_engagement_rank_enabled', '0')");
    $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('public_registration_enabled', '1')");
    $pdo->exec('CREATE TABLE IF NOT EXISTS activity_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event_type VARCHAR(50) NOT NULL,
        title VARCHAR(255) NOT NULL,
        body TEXT NULL,
        actor_name VARCHAR(255) NULL,
        actor_role VARCHAR(50) NULL,
        related_url VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        title VARCHAR(255) NOT NULL,
        body TEXT NULL,
        related_url VARCHAR(255) NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        ip_address VARCHAR(45) NULL,
        succeeded TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX login_attempts_created_at (created_at),
        INDEX login_attempts_email (email),
        INDEX login_attempts_ip_address (ip_address)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS contact_submissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        full_name VARCHAR(255) NOT NULL,
        email VARCHAR(255) NOT NULL,
        organization VARCHAR(255) NULL,
        message TEXT NOT NULL,
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS instructor_alerts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        alert_key VARCHAR(160) NOT NULL UNIQUE,
        alert_type VARCHAR(80) NOT NULL,
        title VARCHAR(255) NOT NULL,
        body TEXT NULL,
        severity VARCHAR(30) NOT NULL DEFAULT "info",
        related_url VARCHAR(255) NULL,
        is_resolved TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS private_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sender_id INT NOT NULL,
        recipient_id INT NOT NULL,
        recipient_group VARCHAR(50) NULL,
        subject VARCHAR(255) NOT NULL,
        body TEXT NOT NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    addColumnIfMissing($pdo, 'private_messages', 'thread_id', 'INT NULL');
    addColumnIfMissing($pdo, 'private_messages', 'parent_id', 'INT NULL');
    $pdo->exec('CREATE TABLE IF NOT EXISTS point_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        event_type VARCHAR(50) NOT NULL,
        points INT NOT NULL DEFAULT 1,
        related_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS report_versions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        report_id INT NOT NULL,
        version_number INT NOT NULL,
        title VARCHAR(255) NOT NULL,
        body TEXT NOT NULL,
        status VARCHAR(50) NOT NULL,
        collaborated_roles TEXT NULL,
        edited_by_user_id INT NULL,
        edited_by_name VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS report_inject_links (
        report_id INT NOT NULL,
        inject_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (report_id, inject_id)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS report_news_links (
        report_id INT NOT NULL,
        news_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (report_id, news_id)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS news_reads (
        user_id INT NOT NULL,
        news_item_id INT NOT NULL,
        read_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, news_item_id)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS incident_reads (
        user_id INT NOT NULL,
        inject_id INT NOT NULL,
        read_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, inject_id)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS report_rubric_scores (
        id INT AUTO_INCREMENT PRIMARY KEY,
        report_id INT NOT NULL,
        reviewer_id INT NOT NULL,
        reviewer_name VARCHAR(255) NOT NULL,
        accuracy INT NOT NULL,
        timeliness INT NOT NULL,
        collaboration INT NOT NULL,
        clarity INT NOT NULL,
        evidence_use INT NOT NULL,
        comments TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS broadcast_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sender_id INT NOT NULL,
        sender_name VARCHAR(255) NOT NULL,
        audience VARCHAR(50) NOT NULL,
        subject VARCHAR(255) NOT NULL,
        body TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS submission_deadlines (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        due_day INT NOT NULL DEFAULT 1,
        due_time TIME NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS news_comments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        news_item_id INT NOT NULL,
        user_id INT NULL,
        author_name VARCHAR(255) NOT NULL,
        author_role VARCHAR(50) NULL,
        comment_text TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (news_item_id) REFERENCES news_items(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS scenario_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        description TEXT NULL,
        package_json LONGTEXT NOT NULL,
        created_by_user_id INT NULL,
        created_by_name VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS exercise_archives (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        simulation_state VARCHAR(50) NOT NULL,
        simulation_day INT NOT NULL,
        snapshot_json LONGTEXT NOT NULL,
        created_by_user_id INT NULL,
        created_by_name VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS observer_notes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        target_type VARCHAR(50) NOT NULL,
        target_id INT NULL,
        target_label VARCHAR(255) NULL,
        simulation_day INT NULL,
        note TEXT NOT NULL,
        created_by_user_id INT NULL,
        created_by_name VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event_type VARCHAR(80) NOT NULL,
        title VARCHAR(255) NOT NULL,
        body TEXT NULL,
        actor_user_id INT NULL,
        actor_name VARCHAR(255) NULL,
        actor_role VARCHAR(50) NULL,
        related_url VARCHAR(255) NULL,
        previous_hash CHAR(64) NULL,
        entry_hash CHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS media_library (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        alt_text VARCHAR(255) NULL,
        media_type VARCHAR(50) NOT NULL DEFAULT "image",
        uploaded_by_user_id INT NULL,
        uploaded_by_name VARCHAR(255) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS rubric_criteria (
        id INT AUTO_INCREMENT PRIMARY KEY,
        label VARCHAR(255) NOT NULL,
        weight DECIMAL(6,2) NOT NULL DEFAULT 1.00,
        max_score INT NOT NULL DEFAULT 5,
        display_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS report_rubric_score_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        report_id INT NOT NULL,
        reviewer_id INT NOT NULL,
        reviewer_name VARCHAR(255) NOT NULL,
        criterion_id INT NULL,
        criterion_label VARCHAR(255) NOT NULL,
        score DECIMAL(8,2) NOT NULL,
        max_score INT NOT NULL DEFAULT 5,
        weight DECIMAL(6,2) NOT NULL DEFAULT 1.00,
        comments TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS student_reflections (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        student_name VARCHAR(255) NOT NULL,
        noticed TEXT NOT NULL,
        information_used TEXT NOT NULL,
        would_do_differently TEXT NOT NULL,
        self_assessment TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL
    )');
    addColumnIfMissing($pdo, 'student_reflections', 'reflection_day', 'INT NULL');
    $reflectionIndex = $pdo->query("SHOW INDEX FROM student_reflections WHERE Key_name = 'unique_student_reflection_day'");
    if (!$reflectionIndex->fetch()) {
        $pdo->exec('ALTER TABLE student_reflections ADD UNIQUE KEY unique_student_reflection_day (user_id, reflection_day)');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS student_task_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        event_type VARCHAR(50) NOT NULL,
        simulation_day INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_student_task_day (user_id, event_type, simulation_day)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS role_sector_overrides (
        position VARCHAR(255) PRIMARY KEY,
        sector_channel VARCHAR(50) NOT NULL,
        updated_by_user_id INT NULL,
        updated_by_name VARCHAR(255) NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )');
    ensurePositionCatalog($pdo);
    $rubricCount = (int)$pdo->query('SELECT COUNT(*) FROM rubric_criteria')->fetchColumn();
    if ($rubricCount === 0) {
        $stmt = $pdo->prepare('INSERT INTO rubric_criteria (label, weight, max_score, display_order, is_active) VALUES (?, ?, 5, ?, 1)');
        foreach (['Accuracy', 'Timeliness', 'Collaboration', 'Clarity', 'Use of evidence/news/injects'] as $index => $label) {
            $stmt->execute([$label, 1, $index + 1]);
        }
    }
    $deadlineCount = (int)$pdo->query('SELECT COUNT(*) FROM submission_deadlines')->fetchColumn();
    $seedStmt = $pdo->prepare("SELECT setting_value FROM simulation_settings WHERE setting_key = 'submission_deadlines_seeded' LIMIT 1");
    $seedStmt->execute();
    $deadlinesSeeded = (string)$seedStmt->fetchColumn();
    if ($deadlineCount === 0 && $deadlinesSeeded !== '1') {
        $stmt = $pdo->prepare('INSERT INTO submission_deadlines (title, due_day, due_time, is_active) VALUES (?, ?, ?, 1)');
        $stmt->execute(['After Action Report (AAR)', 5, null]);
        $pdo->exec("INSERT INTO simulation_settings (setting_key, setting_value) VALUES ('submission_deadlines_seeded', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
    }

    $migration = $pdo->query("SELECT setting_value FROM simulation_settings WHERE setting_key = 'daily_reflections_migrated'")->fetchColumn();
    if ($migration !== '1') {
        $pdo->exec("UPDATE submission_deadlines SET is_active = 0 WHERE (title = 'Day 1 Report Due' AND due_day = 1) OR (title = 'Day 2 Update Due' AND due_day = 2)");
        $pdo->exec("UPDATE submission_deadlines SET title = 'After Action Report (AAR)' WHERE due_day = 5 AND title IN ('Final Report Due', 'After Action Review', 'After Action Review Due')");
        $pdo->exec("INSERT INTO simulation_settings (setting_key, setting_value) VALUES ('daily_reflections_migrated', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
    }

    if (getSimulationSetting($pdo, 'migrations_paused', '0') !== '1') {
        runMigrations($pdo);
        setSimulationSetting($pdo, 'schema_version', $schemaVersion);
    }
    $checked = true;
}

function schemaCodeVersion(): string {
    $parts = [];
    foreach (['db.php', 'migrations.php', 'positions.php', 'schema.php'] as $file) {
        $path = __DIR__ . '/' . $file;
        $parts[] = $file . ':' . (is_file($path) ? filesize($path) . ':' . filemtime($path) : 'missing');
    }
    return substr(md5(implode('|', $parts)), 0, 16);
}

function getSimulationSetting(PDO $pdo, string $key, string $default = ''): string {
    $stmt = $pdo->prepare('SELECT setting_value FROM simulation_settings WHERE setting_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : (string)$value;
}

function setSimulationSetting(PDO $pdo, string $key, string $value): void {
    $stmt = $pdo->prepare('INSERT INTO simulation_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $stmt->execute([$key, $value]);
}

function generateMapIntensityKml(PDO $pdo): bool {
    $currentDay = getCurrentSimulationDay($pdo);
    $stmt = $pdo->prepare('SELECT mi.title, mi.release_day, mi.latitude, mi.longitude FROM map_injects mi WHERE mi.release_day <= ? AND mi.is_cleared = 0 AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized")) AND mi.latitude IS NOT NULL AND mi.longitude IS NOT NULL ORDER BY mi.release_day ASC, mi.id ASC');
    $stmt->execute([$currentDay]);

    $xml = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<kml xmlns="http://www.opengis.net/kml/2.2"><Document>',
        '<name>Simulation incident intensity</name>',
    ];
    foreach ($stmt->fetchAll() as $inject) {
        $day = max(1, min(5, (int)$inject['release_day']));
        $progress = ($day - 1) / 4;
        $radiusKm = 0.45 + ($day * 0.22);
        $radiusLat = $radiusKm / 111;
        $radiusLng = $radiusKm / (111 * max(0.2, cos(deg2rad((float)$inject['latitude']))));
        $coordinates = [];
        for ($step = 0; $step <= 32; $step++) {
            $angle = (2 * pi() * $step) / 32;
            $coordinates[] = (($inject['longitude'] + cos($angle) * $radiusLng) . ',' . ($inject['latitude'] + sin($angle) * $radiusLat) . ',0');
        }
        $red = 255;
        $green = (int)round(205 - ($progress * 135));
        $blue = 45;
        $color = 'aa' . sprintf('%02x%02x%02x', $blue, $green, $red);
        $title = htmlspecialchars((string)$inject['title'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $xml[] = '<Style><PolyStyle><color>' . $color . '</color><outline>1</outline></PolyStyle><LineStyle><color>ee' . sprintf('%02x%02x%02x', $blue, $green, $red) . '</color><width>2</width></LineStyle></Style>';
        $xml[] = '<Placemark><name>' . $title . '</name><Style><PolyStyle><color>' . $color . '</color><outline>1</outline></PolyStyle></Style><Polygon><outerBoundaryIs><LinearRing><coordinates>' . implode(' ', $coordinates) . '</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark>';
    }
    $xml[] = '</Document></kml>';

    $path = dirname(__DIR__) . '/assets/uploads/map-injects/intensity-overlay.kml';
    return file_put_contents($path, implode('', $xml), LOCK_EX) !== false;
}

function getCurrentSimulationDay(PDO $pdo): int {
    $day = (int)getSimulationSetting($pdo, 'current_day', '1');
    return max(1, min(5, $day));
}

function simulationStates(): array {
    return [
        'not_started' => 'Not Started',
        'active' => 'Active',
        'paused' => 'Paused',
        'complete' => 'Complete',
    ];
}

function getSimulationState(PDO $pdo): string {
    $state = getSimulationSetting($pdo, 'simulation_state', 'not_started');
    return array_key_exists($state, simulationStates()) ? $state : 'not_started';
}

function simulationStateLabel(string $state): string {
    $states = simulationStates();
    return $states[$state] ?? 'Not Started';
}

function logActivity(PDO $pdo, string $eventType, string $title, ?string $body = null, ?array $actor = null, ?string $relatedUrl = null): void {
    $stmt = $pdo->prepare('INSERT INTO activity_events (event_type, title, body, actor_name, actor_role, related_url) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $eventType,
        $title,
        $body,
        $actor['full_name'] ?? null,
        $actor['role'] ?? null,
        function_exists('safeRelatedUrl') ? safeRelatedUrl($relatedUrl) : $relatedUrl,
    ]);
    if (in_array($eventType, auditEventTypes(), true)) {
        auditLog($pdo, $eventType, $title, $body, $actor, $relatedUrl);
    }
}

function auditEventTypes(): array {
    return [
        'backup_restored',
        'class_list_imported',
        'demo_seeded',
        'exercise_archived',
        'map_inject_added',
        'map_inject_removed',
        'map_inject_updated',
        'media_uploaded',
        'news_updated',
        'observer_note_added',
        'password_reset_requested',
        'public_registration_setting_changed',
        'report_feedback',
        'report_reviewed',
        'report_updated',
        'role_sector_calibrated',
        'position_add',
        'position_save',
        'position_retire',
        'position_restore',
        'rubric_config_changed',
        'scenario_template_applied',
        'scenario_template_saved',
        'simulation_day_changed',
        'simulation_reset',
        'simulation_state_changed',
        'user_created',
        'user_password_changed',
        'user_password_reset',
        'user_role_changed',
        'user_suspended',
        'user_reactivated',
    ];
}

function auditLog(PDO $pdo, string $eventType, string $title, ?string $body = null, ?array $actor = null, ?string $relatedUrl = null): void {
    $stmt = $pdo->query('SELECT entry_hash FROM audit_log ORDER BY id DESC LIMIT 1');
    $previousHash = $stmt->fetchColumn();
    $previousHash = $previousHash === false ? null : (string)$previousHash;
    $createdAt = date('Y-m-d H:i:s');
    $payload = implode('|', [
        $previousHash ?? '',
        $eventType,
        $title,
        $body ?? '',
        (string)($actor['id'] ?? ''),
        $actor['full_name'] ?? '',
        $actor['role'] ?? '',
        $relatedUrl ?? '',
        $createdAt,
    ]);
    $entryHash = hash('sha256', $payload);
    $insert = $pdo->prepare('INSERT INTO audit_log (event_type, title, body, actor_user_id, actor_name, actor_role, related_url, previous_hash, entry_hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([
        $eventType,
        $title,
        $body,
        (int)($actor['id'] ?? 0) ?: null,
        $actor['full_name'] ?? null,
        $actor['role'] ?? null,
        function_exists('safeRelatedUrl') ? safeRelatedUrl($relatedUrl) : $relatedUrl,
        $previousHash,
        $entryHash,
        $createdAt,
    ]);
}

function addTimelineEvent(PDO $pdo, string $title, string $description): void {
    $stmt = $pdo->prepare('INSERT INTO timeline_events (title, description) VALUES (?, ?)');
    $stmt->execute([$title, $description]);
}

function reportStatuses(): array {
    return [
        'draft' => 'Draft',
        'submitted' => 'Submitted',
        'under_review' => 'Under Review',
        'needs_revision' => 'Needs Revision',
        'accepted' => 'Accepted',
        'rejected' => 'Rejected',
        'finalized' => 'Finalized',
    ];
}

function reportStatusLabel(string $status): string {
    $statuses = reportStatuses();
    return $statuses[$status] ?? ucwords(str_replace('_', ' ', $status));
}

function reportLifecycleHtml(string $currentStatus): string {
    $html = '<ol class="report-lifecycle" aria-label="Report lifecycle">';
    $currentSeen = false;
    foreach (reportStatuses() as $status => $label) {
        $classes = ['lifecycle-step'];
        if ($status === $currentStatus) {
            $classes[] = 'active';
            $currentSeen = true;
        } elseif (!$currentSeen) {
            $classes[] = 'complete';
        }
        $html .= '<li class="' . htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    $html .= '</ol>';
    return $html;
}

function pointEventLabel(string $eventType): string {
    $labels = [
        'report_collaborator' => 'Collaborator Credit',
        'in_person_coordination' => 'In-person Coordination',
        'login' => 'Logins',
        'report_submitted' => 'Reports',
        'report_updated' => 'Report Updates',
        'chat_message' => 'Chats',
        'private_message_sent' => 'Private Messages',
        'news_comment' => 'News Comments',
    ];

    return $labels[$eventType] ?? ucwords(str_replace('_', ' ', $eventType));
}

function studentEngagementDashboardEnabled(PDO $pdo): bool {
    return getSimulationSetting($pdo, 'student_engagement_dashboard_enabled', '1') === '1';
}

function studentEngagementRankEnabled(PDO $pdo): bool {
    return getSimulationSetting($pdo, 'student_engagement_rank_enabled', '0') === '1';
}

function publicRegistrationEnabled(PDO $pdo): bool {
    return getSimulationSetting($pdo, 'public_registration_enabled', '1') === '1';
}

function activeRubricCriteria(PDO $pdo): array {
    $stmt = $pdo->query('SELECT * FROM rubric_criteria WHERE is_active = 1 ORDER BY display_order ASC, id ASC');
    return $stmt->fetchAll();
}

function sectorLabels(): array {
    return array_filter(CHAT_CHANNELS, static fn($label, $key) => !in_array($key, ['all', 'red_team_ops'], true), ARRAY_FILTER_USE_BOTH);
}

function calibratableSectorLabels(): array {
    return array_filter(CHAT_CHANNELS, static fn($label, $key) => !in_array($key, ['all'], true), ARRAY_FILTER_USE_BOTH);
}

function positionSectorChannel(PDO $pdo, string $position): string {
    $position = trim($position);
    if ($position !== '') {
        $stmt = $pdo->prepare('SELECT sector_channel FROM role_sector_overrides WHERE position = ? LIMIT 1');
        $stmt->execute([$position]);
        $override = $stmt->fetchColumn();
        if ($override !== false && array_key_exists((string)$override, CHAT_CHANNELS)) {
            return (string)$override;
        }
    }

    return defaultChatChannelForPosition($position);
}

function positionSectorLabel(PDO $pdo, string $position): string {
    $channel = positionSectorChannel($pdo, $position);
    return CHAT_CHANNELS[$channel] ?? CHAT_CHANNELS['local_city'];
}

function userSectorChannel(PDO $pdo, array $user): string {
    return positionSectorChannel($pdo, (string)($user['position'] ?? ''));
}

function canAccessChatChannelForUser(PDO $pdo, array $user, string $channel): bool {
    if ($channel === 'all') {
        return true;
    }
    if ($channel === 'red_team_ops') {
        return in_array($user['role'] ?? '', ['admin', 'red_team'], true);
    }
    if (in_array($user['role'] ?? '', ['admin', 'red_team'], true)) {
        return true;
    }

    // Someone holding two positions can use the channels of both sectors.
    foreach (userPositionNames($pdo, $user) as $position) {
        if (positionSectorChannel($pdo, $position) === $channel) {
            return true;
        }
    }
    return false;
}

function activeSubmissionDeadlines(PDO $pdo): array {
    $stmt = $pdo->query('SELECT * FROM submission_deadlines WHERE is_active = 1 ORDER BY due_day ASC, due_time ASC, title ASC');
    return $stmt->fetchAll();
}

function submissionDeadlineById(PDO $pdo, int $deadlineId): ?array {
    if ($deadlineId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM submission_deadlines WHERE id = ? LIMIT 1');
    $stmt->execute([$deadlineId]);
    $deadline = $stmt->fetch();
    return $deadline ?: null;
}

function deadlineDisplayLabel(array $deadline): string {
    $label = (string)$deadline['title'] . ' (Day ' . (int)$deadline['due_day'];
    if (!empty($deadline['due_time'])) {
        $label .= ' by ' . substr((string)$deadline['due_time'], 0, 5);
    }
    return $label . ')';
}

function isSubmissionLate(PDO $pdo, ?array $deadline): bool {
    if (!$deadline) {
        return false;
    }

    $currentDay = getCurrentSimulationDay($pdo);
    $dueDay = (int)$deadline['due_day'];
    if ($currentDay > $dueDay) {
        return true;
    }
    if ($currentDay < $dueDay || empty($deadline['due_time'])) {
        return false;
    }

    return date('H:i:s') > (string)$deadline['due_time'];
}

function simulationWriteLockMessage(PDO $pdo, array $user, string $action = 'interact'): ?string {
    if (($user['role'] ?? '') === 'admin') {
        return null;
    }

    $state = getSimulationState($pdo);
    if ($state === 'active') {
        return null;
    }

    if ($state === 'not_started') {
        return 'The simulation has not started yet. This action is locked until the exercise is active.';
    }
    if ($state === 'paused') {
        return 'The simulation is paused. Submissions and live communications are temporarily locked.';
    }
    if ($state === 'complete') {
        return 'The simulation is complete and archived in read-only mode.';
    }

    return 'This action is currently locked.';
}

function saveReportVersion(PDO $pdo, int $reportId, array $editor): void {
    if ($reportId <= 0) {
        return;
    }

    $stmt = $pdo->prepare('SELECT title, body, status, collaborated_roles FROM reports WHERE id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report) {
        return;
    }

    $versionStmt = $pdo->prepare('SELECT COALESCE(MAX(version_number), 0) + 1 FROM report_versions WHERE report_id = ?');
    $versionStmt->execute([$reportId]);
    $versionNumber = (int)$versionStmt->fetchColumn();

    $insertStmt = $pdo->prepare('INSERT INTO report_versions (report_id, version_number, title, body, status, collaborated_roles, edited_by_user_id, edited_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $insertStmt->execute([
        $reportId,
        $versionNumber,
        $report['title'],
        $report['body'],
        $report['status'],
        $report['collaborated_roles'],
        (int)($editor['id'] ?? 0) ?: null,
        $editor['full_name'] ?? null,
    ]);
}

function releasedReportEvidenceOptions(PDO $pdo, int $currentDay): array {
    $day = max(1, min(5, $currentDay));
    $newsStmt = $pdo->prepare('SELECT id, headline, release_day, source_date FROM news_items WHERE release_day <= ? ORDER BY release_day DESC, COALESCE(source_date, DATE(published_at)) DESC, headline ASC');
    $newsStmt->execute([$day]);
    $injectStmt = $pdo->prepare('SELECT id, title, release_day, location FROM map_injects WHERE release_day <= ? AND is_cleared = 0 ORDER BY release_day DESC, created_at DESC, title ASC');
    $injectStmt->execute([$day]);

    return [
        'news' => $newsStmt->fetchAll(),
        'injects' => $injectStmt->fetchAll(),
    ];
}

function selectedReportEvidence(PDO $pdo, int $reportId): array {
    if ($reportId <= 0) {
        return ['news' => [], 'injects' => []];
    }

    $newsStmt = $pdo->prepare('SELECT news_id FROM report_news_links WHERE report_id = ?');
    $newsStmt->execute([$reportId]);
    $injectStmt = $pdo->prepare('SELECT inject_id FROM report_inject_links WHERE report_id = ?');
    $injectStmt->execute([$reportId]);

    return [
        'news' => array_map('intval', $newsStmt->fetchAll(PDO::FETCH_COLUMN)),
        'injects' => array_map('intval', $injectStmt->fetchAll(PDO::FETCH_COLUMN)),
    ];
}

function syncReportEvidenceLinks(PDO $pdo, int $reportId, array $newsIds, array $injectIds): void {
    if ($reportId <= 0) {
        return;
    }

    $newsIds = array_values(array_unique(array_filter(array_map('intval', $newsIds), static fn($id) => $id > 0)));
    $injectIds = array_values(array_unique(array_filter(array_map('intval', $injectIds), static fn($id) => $id > 0)));
    $pdo->prepare('DELETE FROM report_news_links WHERE report_id = ?')->execute([$reportId]);
    $pdo->prepare('DELETE FROM report_inject_links WHERE report_id = ?')->execute([$reportId]);

    if ($newsIds) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO report_news_links (report_id, news_id) SELECT ?, id FROM news_items WHERE id = ?');
        foreach ($newsIds as $newsId) {
            $stmt->execute([$reportId, $newsId]);
        }
    }
    if ($injectIds) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO report_inject_links (report_id, inject_id) SELECT ?, id FROM map_injects WHERE id = ?');
        foreach ($injectIds as $injectId) {
            $stmt->execute([$reportId, $injectId]);
        }
    }
}

function reportEvidenceSummary(PDO $pdo, int $reportId): array {
    if ($reportId <= 0) {
        return ['news' => [], 'injects' => []];
    }

    $newsStmt = $pdo->prepare('SELECT ni.id, ni.headline, ni.release_day, ni.source_date FROM report_news_links rnl JOIN news_items ni ON ni.id = rnl.news_id WHERE rnl.report_id = ? ORDER BY ni.release_day ASC, ni.headline ASC');
    $newsStmt->execute([$reportId]);
    $injectStmt = $pdo->prepare('SELECT mi.id, mi.title, mi.release_day, mi.location FROM report_inject_links ril JOIN map_injects mi ON mi.id = ril.inject_id WHERE ril.report_id = ? ORDER BY mi.release_day ASC, mi.title ASC');
    $injectStmt->execute([$reportId]);

    return [
        'news' => $newsStmt->fetchAll(),
        'injects' => $injectStmt->fetchAll(),
    ];
}

function reportEvidenceHtml(PDO $pdo, int $reportId): string {
    $evidence = reportEvidenceSummary($pdo, $reportId);
    if (!$evidence['news'] && !$evidence['injects']) {
        return '';
    }

    $html = '<section class="evidence-strip"><h3>Linked Evidence</h3>';
    if ($evidence['news']) {
        $html .= '<div><strong>News</strong>';
        foreach ($evidence['news'] as $item) {
            $html .= '<p>Day ' . (int)$item['release_day'] . ' · ' . htmlspecialchars($item['headline'], ENT_QUOTES, 'UTF-8') . (!empty($item['source_date']) ? ' · ' . htmlspecialchars($item['source_date'], ENT_QUOTES, 'UTF-8') : '') . '</p>';
        }
        $html .= '</div>';
    }
    if ($evidence['injects']) {
        $html .= '<div><strong>Map Incidents</strong>';
        foreach ($evidence['injects'] as $item) {
            $html .= '<p>Day ' . (int)$item['release_day'] . ' · ' . htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') . ' · ' . htmlspecialchars($item['location'], ENT_QUOTES, 'UTF-8') . '</p>';
        }
        $html .= '</div>';
    }
    $html .= '</section>';
    return $html;
}

/**
 * Records points for students and red team members. With an $awardKey the
 * award is made at most once per user per key (unique index), e.g.
 * "login:2026-12-07". Returns true when a new award was recorded.
 */
function awardPoint(PDO $pdo, array $user, string $eventType, ?int $relatedId = null, ?int $points = null, ?string $awardKey = null): bool {
    $points ??= function_exists('pointValue') ? pointValue($eventType) : 1;
    $userId = (int)($user['id'] ?? 0);
    if ($userId <= 0 || $points === 0 || !in_array(($user['role'] ?? ''), ['student', 'red_team'], true)) {
        return false;
    }

    if ($awardKey === null) {
        $stmt = $pdo->prepare('INSERT INTO point_events (user_id, event_type, points, related_id) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $eventType, $points, $relatedId]);
        return true;
    }
    $stmt = $pdo->prepare('INSERT IGNORE INTO point_events (user_id, event_type, points, related_id, award_key) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$userId, $eventType, $points, $relatedId, $awardKey]);
    return $stmt->rowCount() > 0;
}

/** Calendar day used for attendance, in ATTENDANCE_TIMEZONE if configured. */
function attendanceDay(?DateTimeInterface $now = null): string {
    $timezone = new DateTimeZone(defined('ATTENDANCE_TIMEZONE') ? (string)ATTENDANCE_TIMEZONE : date_default_timezone_get());
    $now = $now ? DateTimeImmutable::createFromInterface($now) : new DateTimeImmutable('now');
    return $now->setTimezone($timezone)->format('Y-m-d');
}

/** The login/attendance point: once per user per calendar day. */
function awardDailyAttendancePoint(PDO $pdo, array $user, ?string $day = null): bool {
    $day ??= attendanceDay();
    return awardPoint($pdo, $user, 'login', null, 1, 'login:' . $day);
}

function recordStudentTaskEvent(PDO $pdo, array $user, string $eventType, ?int $simulationDay = null): void {
    $userId = (int)($user['id'] ?? 0);
    if ($userId <= 0 || !in_array($user['role'] ?? '', ['student', 'red_team'], true)) {
        return;
    }

    $day = max(1, min(5, $simulationDay ?? getCurrentSimulationDay($pdo)));
    $stmt = $pdo->prepare('INSERT IGNORE INTO student_task_events (user_id, event_type, simulation_day) VALUES (?, ?, ?)');
    $stmt->execute([$userId, $eventType, $day]);
}

function hasStudentTaskEvent(PDO $pdo, int $userId, string $eventType, int $simulationDay): bool {
    if ($userId <= 0) {
        return false;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM student_task_events WHERE user_id = ? AND event_type = ? AND simulation_day = ?');
    $stmt->execute([$userId, $eventType, max(1, min(5, $simulationDay))]);
    return (int)$stmt->fetchColumn() > 0;
}

function notifyUser(PDO $pdo, int $userId, string $title, ?string $body = null, ?string $relatedUrl = null, string $type = 'general'): void {
    if ($userId <= 0) {
        return;
    }

    $statusStmt = $pdo->prepare('SELECT is_suspended FROM users WHERE id = ? LIMIT 1');
    $statusStmt->execute([$userId]);
    if ((int)$statusStmt->fetchColumn() === 1) {
        return;
    }

    $url = function_exists('safeRelatedUrl') ? safeRelatedUrl($relatedUrl) : $relatedUrl;
    if (notificationTypeColumnExists($pdo)) {
        $stmt = $pdo->prepare('INSERT INTO notifications (user_id, title, body, related_url, type) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $title, $body, $url, $type]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO notifications (user_id, title, body, related_url) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $title, $body, $url]);
    }
    bumpUserChanges([$userId]);
}

function notificationTypeColumnExists(PDO $pdo): bool {
    static $exists = null;
    if ($exists === null) {
        try {
            $pdo->query('SELECT type FROM notifications LIMIT 0');
            $exists = true;
        } catch (Throwable $e) {
            $exists = false;
        }
    }
    return $exists;
}

function notifyUsers(PDO $pdo, array $userIds, string $title, ?string $body = null, ?string $relatedUrl = null, string $type = 'general'): void {
    foreach (array_unique(array_map('intval', $userIds)) as $userId) {
        notifyUser($pdo, $userId, $title, $body, $relatedUrl, $type);
    }
}

function notifyAllUsers(PDO $pdo, string $title, ?string $body = null, ?string $relatedUrl = null, ?int $excludeUserId = null, string $type = 'general'): void {
    $stmt = $pdo->query('SELECT id FROM users WHERE is_suspended = 0');
    $userIds = [];
    foreach ($stmt->fetchAll() as $user) {
        $userId = (int)$user['id'];
        if ($excludeUserId !== null && $userId === $excludeUserId) {
            continue;
        }
        $userIds[] = $userId;
    }

    notifyUsers($pdo, $userIds, $title, $body, $relatedUrl, $type);
}

function notifyRoles(PDO $pdo, array $roles, string $title, ?string $body = null, ?string $relatedUrl = null, ?int $excludeUserId = null, string $type = 'general'): void {
    if (!$roles) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($roles), '?'));
    $stmt = $pdo->prepare("SELECT id FROM users WHERE is_suspended = 0 AND role IN ($placeholders)");
    $stmt->execute(array_values($roles));
    $userIds = [];
    foreach ($stmt->fetchAll() as $user) {
        $userId = (int)$user['id'];
        if ($excludeUserId !== null && $userId === $excludeUserId) {
            continue;
        }
        $userIds[] = $userId;
    }

    notifyUsers($pdo, $userIds, $title, $body, $relatedUrl, $type);
}

function raiseInstructorAlert(PDO $pdo, string $alertKey, string $alertType, string $title, ?string $body = null, string $severity = 'info', ?string $relatedUrl = null): bool {
    $safeUrl = function_exists('safeRelatedUrl') ? safeRelatedUrl($relatedUrl) : $relatedUrl;
    $stmt = $pdo->prepare('INSERT IGNORE INTO instructor_alerts (alert_key, alert_type, title, body, severity, related_url) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$alertKey, $alertType, $title, $body, $severity, $safeUrl]);
    $created = $stmt->rowCount() > 0;
    if ($created) {
        notifyRoles($pdo, ['admin'], 'Instructor alert: ' . $title, $body, $safeUrl);
    }

    return $created;
}

function generateInstructorAlerts(PDO $pdo): void {
    $currentDay = getCurrentSimulationDay($pdo);
    $state = getSimulationState($pdo);

    $deadlineStmt = $pdo->query('SELECT id, title, due_day, due_time FROM submission_deadlines WHERE is_active = 1 ORDER BY due_day ASC, due_time ASC, title ASC');
    $missingStmt = $pdo->prepare('SELECT COUNT(*) FROM users u WHERE u.role = "student" AND u.is_suspended = 0 AND NOT EXISTS (SELECT 1 FROM reports r WHERE (r.user_id = u.id OR (r.user_id IS NULL AND r.submitted_by_name = u.full_name)) AND r.deadline_id = ? AND r.status <> "draft")');
    // The AAR is due from red team members as well as students.
    $missingAarStmt = $pdo->prepare('SELECT COUNT(*) FROM users u WHERE u.role IN ("student", "red_team") AND u.is_suspended = 0 AND NOT EXISTS (SELECT 1 FROM reports r WHERE (r.user_id = u.id OR (r.user_id IS NULL AND r.submitted_by_name = u.full_name)) AND r.deadline_id = ? AND r.status <> "draft")');
    $aarDeadline = afterActionReportDeadline($pdo);
    foreach ($deadlineStmt->fetchAll() as $deadline) {
        $dueDay = (int)$deadline['due_day'];
        $pastDue = $currentDay > $dueDay || ($currentDay === $dueDay && !empty($deadline['due_time']) && date('H:i:s') > (string)$deadline['due_time']);
        if (!$pastDue) {
            continue;
        }
        $countStmt = ($aarDeadline && (int)$aarDeadline['id'] === (int)$deadline['id']) ? $missingAarStmt : $missingStmt;
        $countStmt->execute([(int)$deadline['id']]);
        $missing = (int)$countStmt->fetchColumn();
        if ($missing > 0) {
            raiseInstructorAlert(
                $pdo,
                'deadline_missed:' . (int)$deadline['id'],
                'deadline_missed',
                'Deadline missed: ' . (string)$deadline['title'],
                $missing . ' active student' . ($missing === 1 ? ' has' : 's have') . ' not submitted for this deadline.',
                'warning',
                'public/report_deadlines.php'
            );
        }
    }

    if ($state === 'active') {
        $lastChat = $pdo->query('SELECT MAX(created_at) FROM chat_messages')->fetchColumn();
        $inactive = $lastChat === null || $lastChat === false || strtotime((string)$lastChat) < strtotime('-60 minutes');
        if ($inactive) {
            raiseInstructorAlert(
                $pdo,
                'chat_inactivity:' . date('Y-m-d-H'),
                'chat_inactivity',
                'High chat inactivity',
                'No public chat messages have been posted in the last hour while the simulation is active.',
                'warning',
                'public/chat.php'
            );
        }
    }

    $injectStmt = $pdo->prepare('SELECT id, title, release_day, created_at FROM map_injects mi WHERE mi.release_day <= ? AND mi.created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status <> "draft") AND NOT EXISTS (SELECT 1 FROM reports r WHERE r.status <> "draft" AND r.report_day >= mi.release_day AND r.created_at >= mi.created_at AND NOT EXISTS (SELECT 1 FROM report_inject_links ril2 WHERE ril2.report_id = r.id)) ORDER BY mi.release_day ASC, mi.created_at ASC LIMIT 20');
    $injectStmt->execute([$currentDay]);
    foreach ($injectStmt->fetchAll() as $inject) {
        raiseInstructorAlert(
            $pdo,
            'inject_no_response:' . (int)$inject['id'],
            'inject_no_response',
            'Map inject has no linked report response',
            (string)$inject['title'] . ' was released on Day ' . (int)$inject['release_day'] . ' and no later report response is visible.',
            'warning',
            'public/map_live.php'
        );
    }
}

function reportOwnerIds(PDO $pdo, int $reportId): array {
    $stmt = $pdo->prepare('SELECT reports.user_id, reports.submitted_by_name, users.id AS matched_user_id FROM reports LEFT JOIN users ON reports.user_id IS NULL AND users.full_name = reports.submitted_by_name WHERE reports.id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report) {
        return [];
    }

    return array_values(array_filter([
        (int)($report['user_id'] ?? 0),
        (int)($report['matched_user_id'] ?? 0),
    ]));
}

function addColumnIfMissing(PDO $pdo, string $table, string $column, string $definition): void {
    $tableStmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $tableStmt->execute([$table]);
    if ((int)$tableStmt->fetchColumn() === 0) {
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function dailyReflectionPrompt(): string {
    return 'What did you accomplish today in your role within the simulation? What could you have done better?';
}

function afterActionReportQuestions(bool $redTeam = false): array {
    $questions = [
        'Provide a detailed assessment of your work throughout the duration of the simulation.',
        'How well did you integrate into your team?',
        'Were you able to address issues that arose in the simulation effectively?',
        'What could you have done better?',
        'What did you learn from your participation in the simulation?',
        'What changes would you like to see in the simulation if you were to participate in another simulation in the future?',
    ];
    if ($redTeam) {
        // Red team variant: same core questions, plus their reviewer role.
        $questions[] = 'Red team: how effective was your review work (quality, timeliness and fairness of the feedback you gave on reports)?';
        $questions[] = 'Red team: which weaknesses in the response did your reviews or injects expose, and how did teams respond?';
    }
    return $questions;
}

/** Roles that submit daily reflections and the AAR (not tied to an agency or sector). */
function canSubmitReflections(array $user): bool {
    return in_array($user['role'] ?? '', ['student', 'red_team'], true);
}

function dailyReflectionForDay(PDO $pdo, int $userId, int $day): ?array {
    $stmt = $pdo->prepare('SELECT * FROM student_reflections WHERE user_id = ? AND reflection_day = ? LIMIT 1');
    $stmt->execute([$userId, $day]);
    return $stmt->fetch() ?: null;
}

function afterActionReportDeadline(PDO $pdo): ?array {
    $stmt = $pdo->query("SELECT * FROM submission_deadlines WHERE is_active = 1 AND due_day = 5 AND (title LIKE '%After Action%' OR title LIKE '%AAR%' OR title = 'Final Report Due') ORDER BY id LIMIT 1");
    return $stmt->fetch() ?: null;
}
