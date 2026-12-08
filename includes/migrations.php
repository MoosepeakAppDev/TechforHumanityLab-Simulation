<?php
// Versioned, reversible schema migrations.
//
// Each entry has an `up` and a `down` callable. Migrations are applied in key
// order by runMigrations() (called from ensureDatabaseSchema) and recorded in
// `schema_migrations`. Roll back with:  php tools/migrate.php down [steps]
//
// Rules for new migrations:
//  * Additive only in `up` (new tables / nullable columns / indexes). Never
//    rewrite or delete existing participant data.
//  * `down` must remove exactly what `up` added, so a rollback returns the
//    schema to its previous shape. Rows written into new tables are lost on
//    rollback; rows in pre-existing tables are never touched.
//  * MySQL DDL auto-commits, so every step must be safe to re-run (use the
//    helpers below, which check before changing anything).

function migrationTableExists(PDO $pdo, string $table): bool {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function migrationColumnExists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function migrationIndexExists(PDO $pdo, string $table, string $index): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $stmt->execute([$table, $index]);
    return (int)$stmt->fetchColumn() > 0;
}

function migrationAddColumn(PDO $pdo, string $table, string $column, string $definition): void {
    if (migrationTableExists($pdo, $table) && !migrationColumnExists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function migrationDropColumn(PDO $pdo, string $table, string $column): void {
    if (migrationTableExists($pdo, $table) && migrationColumnExists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `$table` DROP COLUMN `$column`");
    }
}

function migrationAddIndex(PDO $pdo, string $table, string $index, string $definition): void {
    if (migrationTableExists($pdo, $table) && !migrationIndexExists($pdo, $table, $index)) {
        $pdo->exec("ALTER TABLE `$table` ADD $definition");
    }
}

function migrationDropIndex(PDO $pdo, string $table, string $index): void {
    if (migrationTableExists($pdo, $table) && migrationIndexExists($pdo, $table, $index)) {
        $pdo->exec("ALTER TABLE `$table` DROP INDEX `$index`");
    }
}

function migrationDropTable(PDO $pdo, string $table): void {
    $pdo->exec("DROP TABLE IF EXISTS `$table`");
}

function appMigrations(): array {
    return [
        // Step 1.1: idempotent report submission.
        '2026_12_07_01_report_submission_token' => [
            'up' => static function (PDO $pdo): void {
                migrationAddColumn($pdo, 'reports', 'submission_token', 'VARCHAR(64) NULL');
                migrationAddIndex($pdo, 'reports', 'reports_submission_token_unique', 'UNIQUE INDEX reports_submission_token_unique (submission_token)');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropIndex($pdo, 'reports', 'reports_submission_token_unique');
                migrationDropColumn($pdo, 'reports', 'submission_token');
            },
        ],
        // Step 1.2: server-side autosave of in-progress forms (reports, reflections, notes).
        '2026_12_07_02_autosave_drafts' => [
            'up' => static function (PDO $pdo): void {
                $pdo->exec('CREATE TABLE IF NOT EXISTS autosave_drafts (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    draft_key VARCHAR(120) NOT NULL,
                    payload MEDIUMTEXT NOT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE KEY autosave_drafts_user_key (user_id, draft_key)
                )');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropTable($pdo, 'autosave_drafts');
            },
        ],
        // Step 1.4: one-off point awards (daily login/attendance, per-report credits).
        '2026_12_07_03_point_award_key' => [
            'up' => static function (PDO $pdo): void {
                migrationAddColumn($pdo, 'point_events', 'award_key', 'VARCHAR(120) NULL');
                migrationAddIndex($pdo, 'point_events', 'point_events_user_award_key', 'UNIQUE INDEX point_events_user_award_key (user_id, award_key)');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropIndex($pdo, 'point_events', 'point_events_user_award_key');
                migrationDropColumn($pdo, 'point_events', 'award_key');
            },
        ],
        // Step 1.5: one account can hold more than one simulation position.
        '2026_12_07_04_user_positions' => [
            'up' => static function (PDO $pdo): void {
                $pdo->exec('CREATE TABLE IF NOT EXISTS user_positions (
                    user_id INT NOT NULL,
                    position VARCHAR(255) NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (user_id, position),
                    INDEX user_positions_position (position)
                )');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropTable($pdo, 'user_positions');
            },
        ],
        // Step 2: typed notifications, per-user mutes, chat read markers.
        '2026_12_08_05_notification_center' => [
            'up' => static function (PDO $pdo): void {
                migrationAddColumn($pdo, 'notifications', 'type', "VARCHAR(40) NOT NULL DEFAULT 'general'");
                migrationAddIndex($pdo, 'notifications', 'notifications_user_read_id', 'INDEX notifications_user_read_id (user_id, is_read, id)');
                migrationAddIndex($pdo, 'private_messages', 'private_messages_recipient_read', 'INDEX private_messages_recipient_read (recipient_id, is_read)');
                migrationAddIndex($pdo, 'chat_messages', 'chat_messages_channel_id', 'INDEX chat_messages_channel_id (channel, id)');
                $pdo->exec('CREATE TABLE IF NOT EXISTS notification_mutes (
                    user_id INT NOT NULL,
                    type VARCHAR(40) NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (user_id, type)
                )');
                $pdo->exec('CREATE TABLE IF NOT EXISTS chat_reads (
                    user_id INT NOT NULL,
                    channel VARCHAR(50) NOT NULL,
                    last_read_id INT NOT NULL DEFAULT 0,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (user_id, channel)
                )');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropTable($pdo, 'chat_reads');
                migrationDropTable($pdo, 'notification_mutes');
                migrationDropIndex($pdo, 'chat_messages', 'chat_messages_channel_id');
                migrationDropIndex($pdo, 'private_messages', 'private_messages_recipient_read');
                migrationDropIndex($pdo, 'notifications', 'notifications_user_read_id');
                migrationDropColumn($pdo, 'notifications', 'type');
            },
        ],
        // Step 2/4: tagged collaborators resolved to user accounts. The existing
        // reports.collaborated_roles text is kept as-is; this table is derived
        // from it (backfilled here) and kept in sync on every save.
        '2026_12_08_06_report_collaborators' => [
            'up' => static function (PDO $pdo): void {
                $pdo->exec('CREATE TABLE IF NOT EXISTS report_collaborators (
                    report_id INT NOT NULL,
                    user_id INT NOT NULL,
                    position VARCHAR(255) NULL,
                    source VARCHAR(20) NOT NULL DEFAULT "position",
                    added_by_user_id INT NULL,
                    notified_at DATETIME NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (report_id, user_id),
                    INDEX report_collaborators_user (user_id)
                )');
                // Backfill from existing tags; mark as already notified so no
                // notifications fire for historical reports.
                $pdo->exec("INSERT IGNORE INTO report_collaborators (report_id, user_id, position, notified_at)
                    SELECT r.id, u.id, u.position, NOW() FROM reports r
                    JOIN users u ON u.position <> '' AND CONCAT('; ', r.collaborated_roles, '; ') LIKE CONCAT('%; ', u.position, '; %')
                    WHERE r.collaborated_roles IS NOT NULL AND r.collaborated_roles <> '' AND u.id <> COALESCE(r.user_id, 0)");
                if (migrationTableExists($pdo, 'user_positions')) {
                    $pdo->exec("INSERT IGNORE INTO report_collaborators (report_id, user_id, position, notified_at)
                        SELECT r.id, up.user_id, up.position, NOW() FROM reports r
                        JOIN user_positions up ON CONCAT('; ', r.collaborated_roles, '; ') LIKE CONCAT('%; ', up.position, '; %')
                        WHERE r.collaborated_roles IS NOT NULL AND r.collaborated_roles <> '' AND up.user_id <> COALESCE(r.user_id, 0)");
                }
            },
            'down' => static function (PDO $pdo): void {
                migrationDropTable($pdo, 'report_collaborators');
            },
        ],
        // Step 3: remember when someone dismissed the "add a profile photo" prompt.
        '2026_12_08_07_photo_prompt' => [
            'up' => static function (PDO $pdo): void {
                migrationAddColumn($pdo, 'users', 'photo_prompt_dismissed_at', 'DATETIME NULL');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropColumn($pdo, 'users', 'photo_prompt_dismissed_at');
            },
        ],
        // Step 4: which roles an incident needs, and its supporting article/document.
        '2026_12_08_08_incident_roles_and_sources' => [
            'up' => static function (PDO $pdo): void {
                migrationAddColumn($pdo, 'map_injects', 'required_positions', 'TEXT NULL');
                migrationAddColumn($pdo, 'map_injects', 'news_item_id', 'INT NULL');
                migrationAddColumn($pdo, 'map_injects', 'document_url', 'VARCHAR(500) NULL');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropColumn($pdo, 'map_injects', 'document_url');
                migrationDropColumn($pdo, 'map_injects', 'news_item_id');
                migrationDropColumn($pdo, 'map_injects', 'required_positions');
            },
        ],
        // Step 5: per-incident chat threads and "who is editing" presence.
        '2026_12_08_09_incident_chat_and_edit_presence' => [
            'up' => static function (PDO $pdo): void {
                migrationAddColumn($pdo, 'chat_messages', 'inject_id', 'INT NULL');
                migrationAddIndex($pdo, 'chat_messages', 'chat_messages_inject_id', 'INDEX chat_messages_inject_id (inject_id, id)');
                $pdo->exec('CREATE TABLE IF NOT EXISTS report_edit_sessions (
                    report_id INT NOT NULL,
                    user_id INT NOT NULL,
                    user_name VARCHAR(255) NOT NULL,
                    last_seen_at DATETIME NOT NULL,
                    PRIMARY KEY (report_id, user_id)
                )');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropTable($pdo, 'report_edit_sessions');
                migrationDropIndex($pdo, 'chat_messages', 'chat_messages_inject_id');
                migrationDropColumn($pdo, 'chat_messages', 'inject_id');
            },
        ],
        // Step 5.2: who last saved a report (for edit-conflict warnings).
        '2026_12_08_10_report_last_editor' => [
            'up' => static function (PDO $pdo): void {
                migrationAddColumn($pdo, 'reports', 'last_edited_by_user_id', 'INT NULL');
                migrationAddColumn($pdo, 'reports', 'last_edited_by_name', 'VARCHAR(255) NULL');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropColumn($pdo, 'reports', 'last_edited_by_name');
                migrationDropColumn($pdo, 'reports', 'last_edited_by_user_id');
            },
        ],
        // Step 6: in-person coordination logged on a report.
        '2026_12_08_11_report_coordination' => [
            'up' => static function (PDO $pdo): void {
                $pdo->exec('CREATE TABLE IF NOT EXISTS report_coordination (
                    report_id INT NOT NULL,
                    participant_user_id INT NOT NULL,
                    logged_by_user_id INT NOT NULL,
                    note VARCHAR(500) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (report_id, participant_user_id)
                )');
            },
            'down' => static function (PDO $pdo): void {
                migrationDropTable($pdo, 'report_coordination');
            },
        ],
    ];
}

function ensureMigrationsTable(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        migration VARCHAR(190) PRIMARY KEY,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )');
}

function appliedMigrations(PDO $pdo): array {
    ensureMigrationsTable($pdo);
    return $pdo->query('SELECT migration FROM schema_migrations ORDER BY migration ASC')->fetchAll(PDO::FETCH_COLUMN);
}

/** Applies every pending migration in order. Returns the names applied. */
function runMigrations(PDO $pdo): array {
    $applied = array_flip(appliedMigrations($pdo));
    $migrations = appMigrations();
    ksort($migrations);
    $ran = [];
    $record = $pdo->prepare('INSERT INTO schema_migrations (migration) VALUES (?)');
    foreach ($migrations as $name => $migration) {
        if (isset($applied[$name])) {
            continue;
        }
        ($migration['up'])($pdo);
        $record->execute([$name]);
        $ran[] = $name;
    }
    return $ran;
}

/** Reverts the most recently applied migrations. Returns the names reverted. */
function rollbackMigrations(PDO $pdo, int $steps = 1): array {
    $migrations = appMigrations();
    $applied = array_reverse(appliedMigrations($pdo));
    $reverted = [];
    $delete = $pdo->prepare('DELETE FROM schema_migrations WHERE migration = ?');
    foreach (array_slice($applied, 0, max(0, $steps)) as $name) {
        if (!isset($migrations[$name])) {
            throw new RuntimeException('Cannot roll back unknown migration ' . $name);
        }
        ($migrations[$name]['down'])($pdo);
        $delete->execute([$name]);
        $reverted[] = $name;
    }
    return $reverted;
}
