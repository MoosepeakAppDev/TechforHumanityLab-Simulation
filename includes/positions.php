<?php
// The config list seeds the catalog once; all live choices come from the database.
function ensurePositionCatalog(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS simulation_positions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL UNIQUE,
        is_active TINYINT(1) NOT NULL DEFAULT 1
    )');
    if (getSimulationSetting($pdo, 'positions_catalog_seeded') === '1') {
        return;
    }
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare('INSERT IGNORE INTO simulation_positions (name) VALUES (?)');
        foreach (SIMULATION_POSITIONS as $name) {
            $insert->execute([$name]);
        }
        // Preserve assignments from older/custom installations too.
        foreach ($pdo->query("SELECT DISTINCT position FROM users WHERE position IS NOT NULL AND TRIM(position) <> ''")->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $insert->execute([$name]);
        }
        setSimulationSetting($pdo, 'positions_catalog_seeded', '1');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function simulationPositions(PDO $pdo): array {
    return $pdo->query('SELECT name FROM simulation_positions WHERE is_active = 1 ORDER BY name ASC')->fetchAll(PDO::FETCH_COLUMN);
}

function validatePositionName(string $name): string {
    $name = trim($name);
    if ($name === '' || preg_match('//u', $name) !== 1 || preg_match_all('/./us', $name) > 255 || preg_match('/[;\x00-\x1F\x7F]/u', $name)) {
        throw new RuntimeException('Enter a position name of 1–255 characters without semicolons or control characters.');
    }
    return $name;
}

// Caller supplies a validated sector and an authenticated admin. Keep user moves
// and catalog changes atomic; historical report labels are deliberately snapshots.
function manageSimulationPosition(PDO $pdo, array $actor, string $action, int $id, string $name, string $sector, int $replacementId = 0): string {
    if (($actor['role'] ?? '') !== 'admin') {
        throw new RuntimeException('Only administrators can manage positions.');
    }
    if (!in_array($action, ['add', 'save', 'retire', 'restore'], true)) {
        throw new RuntimeException('Choose a valid position action.');
    }
    if (in_array($action, ['add', 'save'], true)) {
        $name = validatePositionName($name);
        if (!array_key_exists($sector, calibratableSectorLabels())) {
            throw new RuntimeException('Choose a valid sector.');
        }
    }
    $pdo->beginTransaction();
    try {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $rows = $pdo->query('SELECT id, name, is_active FROM simulation_positions ORDER BY id' . $lock)->fetchAll();
        $byId = array_column($rows, null, 'id');
        $current = $byId[$id] ?? null;
        if ($action !== 'add' && !$current) {
            throw new RuntimeException('This position no longer exists. Refresh the page.');
        }
        if ($action === 'add' || $action === 'save') {
            // The unique index also catches database collation equivalents.
            $duplicate = $pdo->prepare('SELECT id FROM simulation_positions WHERE name = ? AND id <> ?');
            $duplicate->execute([$name, $action === 'add' ? 0 : $id]);
            if ($duplicate->fetchColumn() !== false) {
                throw new RuntimeException('That position already exists. Edit or restore it below.');
            }
            if ($action === 'add') {
                $pdo->prepare('INSERT INTO simulation_positions (name) VALUES (?)')->execute([$name]);
                $result = 'Position added: ' . $name;
            } else {
                if (!(int)$current['is_active']) {
                    throw new RuntimeException('Restore this position before editing it.');
                }
                $pdo->prepare('UPDATE simulation_positions SET name = ? WHERE id = ?')->execute([$name, $id]);
                $pdo->prepare('UPDATE users SET position = ? WHERE position = ?')->execute([$name, $current['name']]);
                moveAdditionalPositionHolders($pdo, $current['name'], $name);
                $result = 'Position updated: ' . $current['name'] . ' → ' . $name;
            }
            $result .= ' (Sector: ' . CHAT_CHANNELS[$sector] . ').';
            $pdo->prepare('INSERT INTO role_sector_overrides (position, sector_channel, updated_by_user_id, updated_by_name) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE sector_channel = VALUES(sector_channel), updated_by_user_id = VALUES(updated_by_user_id), updated_by_name = VALUES(updated_by_name)')->execute([$name, $sector, $actor['id'], $actor['full_name']]);
        } elseif ($action === 'retire') {
            if (!(int)$current['is_active']) {
                throw new RuntimeException('This position is already retired.');
            }
            $replacement = $byId[$replacementId] ?? null;
            if ($replacementId !== 0 && (!$replacement || !(int)$replacement['is_active'] || $replacementId === $id)) {
                throw new RuntimeException('Choose a different active position for reassignment.');
            }
            $count = $pdo->prepare('SELECT COUNT(*) FROM users WHERE position = ?');
            $count->execute([$current['name']]);
            $assigned = (int)$count->fetchColumn() + countAdditionalPositionHolders($pdo, $current['name']);
            if ($assigned > 0 && !$replacement) {
                throw new RuntimeException('This position has assigned users. Choose a replacement or reassign them in Manage Roles first.');
            }
            if ($replacement) {
                $pdo->prepare('UPDATE users SET position = ? WHERE position = ?')->execute([$replacement['name'], $current['name']]);
                moveAdditionalPositionHolders($pdo, $current['name'], $replacement['name']);
            }
            $pdo->prepare('UPDATE simulation_positions SET is_active = 0 WHERE id = ?')->execute([$id]);
            $result = 'Position retired: ' . $current['name'] . '. ' . $assigned . ' users reassigned' . ($replacement ? ' to ' . $replacement['name'] : '') . '.';
        } else {
            $pdo->prepare('UPDATE simulation_positions SET is_active = 1 WHERE id = ?')->execute([$id]);
            $result = 'Position restored: ' . $current['name'];
        }
        logActivity($pdo, 'position_' . $action, 'Simulation position changed', $result, $actor, 'public/manage_positions.php');
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        if ($e instanceof PDOException && $e->getCode() === '23000') {
            throw new RuntimeException('That position name already exists. Choose a different name.');
        }
        throw $e;
    }
}

// Merge backup/template catalogs without removing positions from the current site.
// Keep positions with assigned users active so a restore cannot strand accounts.
function restorePositionCatalog(PDO $pdo, array $rows): int {
    $save = $pdo->prepare('INSERT INTO simulation_positions (name, is_active) VALUES (?, ?) ON DUPLICATE KEY UPDATE is_active = VALUES(is_active)');
    $assigned = $pdo->prepare('SELECT COUNT(*) FROM users WHERE position = ?');
    $count = 0;
    foreach ($rows as $row) {
        $name = validatePositionName((string)($row['name'] ?? ''));
        $assigned->execute([$name]);
        $active = (string)($row['is_active'] ?? '1') === '0' && (int)$assigned->fetchColumn() === 0 ? 0 : 1;
        $save->execute([$name, $active]);
        $count++;
    }
    return $count;
}

// Additional positions (user_positions) follow catalog renames and retirements.
function countAdditionalPositionHolders(PDO $pdo, string $position): int {
    if (!migrationTableExists($pdo, 'user_positions')) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM user_positions WHERE position = ?');
    $stmt->execute([$position]);
    return (int)$stmt->fetchColumn();
}

function moveAdditionalPositionHolders(PDO $pdo, string $from, string $to): void {
    if (!migrationTableExists($pdo, 'user_positions')) {
        return;
    }
    $holders = $pdo->prepare('SELECT user_id FROM user_positions WHERE position = ?');
    $holders->execute([$from]);
    $has = $pdo->prepare('SELECT COUNT(*) FROM user_positions WHERE user_id = ? AND position = ?');
    $primary = $pdo->prepare('SELECT position FROM users WHERE id = ?');
    $insert = $pdo->prepare('INSERT INTO user_positions (user_id, position) VALUES (?, ?)');
    foreach ($holders->fetchAll(PDO::FETCH_COLUMN) as $userId) {
        $has->execute([$userId, $to]);
        $primary->execute([$userId]);
        if ((int)$has->fetchColumn() === 0 && (string)$primary->fetchColumn() !== $to) {
            $insert->execute([$userId, $to]);
        }
    }
    $pdo->prepare('DELETE FROM user_positions WHERE position = ?')->execute([$from]);
}
