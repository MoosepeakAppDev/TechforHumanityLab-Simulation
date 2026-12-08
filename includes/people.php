<?php
// People: avatars, presence and the personnel directory.

if (!defined('PRESENCE_ACTIVE_MINUTES')) {
    define('PRESENCE_ACTIVE_MINUTES', 10);
}

function personInitials(string $name): string {
    $initials = '';
    foreach (preg_split('/\s+/', trim($name)) as $part) {
        if ($part !== '') {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        if (mb_strlen($initials) >= 2) {
            break;
        }
    }
    return $initials ?: '?';
}

/**
 * Profile photo, or a default initials avatar. Decorative (alt="") because the
 * person's name is always shown next to it.
 */
function avatarHtml(array $person, string $size = 'md'): string {
    $path = trim((string)($person['profile_image_path'] ?? ''));
    $url = $path !== '' ? appResourceUrl($path) : '';
    $class = 'avatar avatar-' . preg_replace('/[^a-z]/', '', $size);
    if ($url !== '') {
        return '<img class="' . $class . '" src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" alt="" loading="lazy" decoding="async">';
    }
    $hue = hexdec(substr(md5((string)($person['full_name'] ?? '')), 0, 2)) * 360 / 255;
    return '<span class="' . $class . ' avatar-initials" style="--avatar-hue:' . (int)$hue . '" aria-hidden="true">' . htmlspecialchars(personInitials((string)($person['full_name'] ?? '')), ENT_QUOTES, 'UTF-8') . '</span>';
}

/** Sector shown for a position; Red Team positions always show as Red Team. */
function positionDisplaySector(PDO $pdo, string $position): string {
    if ($position === '') {
        return 'No sector';
    }
    return isRedTeamPosition($pdo, $position) ? 'Red Team' : positionSectorLabel($pdo, $position);
}

function presenceLabel(string $presence): string {
    return ['active' => 'Active now', 'today' => 'Present today', 'away' => 'Not seen today'][$presence] ?? 'Not seen today';
}

/**
 * Every active position with whoever holds it (primary or additional role),
 * plus anyone whose position is no longer in the catalog. Each occupant gets a
 * presence state: active (seen in the last PRESENCE_ACTIVE_MINUTES), today
 * (checked in today or seen today) or away.
 */
function personnelDirectory(PDO $pdo): array {
    $today = 'login:' . attendanceDay();
    $stmt = $pdo->prepare('SELECT u.id, u.full_name, u.role, u.position, u.profile_image_path, u.last_seen_at,
            (u.last_seen_at >= DATE_SUB(NOW(), INTERVAL ' . (int)PRESENCE_ACTIVE_MINUTES . ' MINUTE)) AS active_now,
            (DATE(u.last_seen_at) = CURDATE() OR EXISTS (SELECT 1 FROM point_events pe WHERE pe.user_id = u.id AND pe.award_key = ?)) AS present_today
        FROM users u WHERE u.is_suspended = 0 ORDER BY u.full_name ASC');
    $stmt->execute([$today]);
    $people = [];
    $instructors = [];
    foreach ($stmt->fetchAll() as $row) {
        $row['presence'] = (int)$row['active_now'] === 1 ? 'active' : ((int)$row['present_today'] === 1 ? 'today' : 'away');
        if ($row['role'] === 'admin') {
            // Instructors are listed in their own group, not as holders of a simulation role.
            $instructors[] = $row + ['holding' => 'staff'];
            continue;
        }
        $people[(int)$row['id']] = $row;
    }
    $holdings = [];
    foreach ($people as $id => $person) {
        if (trim((string)$person['position']) !== '') {
            $holdings[(string)$person['position']][$id] = 'primary';
        }
    }
    foreach ($pdo->query('SELECT user_id, position FROM user_positions')->fetchAll() as $row) {
        if (isset($people[(int)$row['user_id']])) {
            $holdings[(string)$row['position']][(int)$row['user_id']] ??= 'additional';
        }
    }
    $positions = simulationPositions($pdo);
    foreach (array_keys($holdings) as $held) {
        if (!in_array($held, $positions, true)) {
            $positions[] = $held;
        }
    }
    sort($positions, SORT_NATURAL | SORT_FLAG_CASE);
    $directory = [];
    if ($instructors) {
        $directory[] = [
            'position' => 'Instructors',
            'sector' => 'Instructors',
            'occupants' => $instructors,
            'vacant' => false,
            'staff' => true,
        ];
    }
    foreach ($positions as $position) {
        $occupants = [];
        foreach ($holdings[$position] ?? [] as $userId => $kind) {
            $occupants[] = $people[$userId] + ['holding' => $kind];
        }
        $directory[] = [
            'position' => $position,
            'sector' => positionDisplaySector($pdo, $position),
            'occupants' => $occupants,
            'vacant' => $occupants === [],
            'staff' => false,
        ];
    }
    return $directory;
}

/** Applies the directory filters: q (name/position/sector), sector, presence, filled. */
function filterPersonnelDirectory(array $directory, array $filters): array {
    $q = mb_strtolower(trim((string)($filters['q'] ?? '')));
    $sector = (string)($filters['sector'] ?? '');
    $presence = (string)($filters['presence'] ?? '');
    $filledOnly = !empty($filters['filled']);
    $result = [];
    foreach ($directory as $entry) {
        if ($sector !== '' && $entry['sector'] !== $sector) {
            continue;
        }
        if ($filledOnly && $entry['vacant']) {
            continue;
        }
        $occupants = $entry['occupants'];
        if ($presence === 'active') {
            $occupants = array_values(array_filter($occupants, static fn($p) => $p['presence'] === 'active'));
        } elseif ($presence === 'today') {
            $occupants = array_values(array_filter($occupants, static fn($p) => $p['presence'] !== 'away'));
        }
        if ($presence !== '' && !$occupants) {
            continue;
        }
        if ($q !== '') {
            $positionMatch = str_contains(mb_strtolower($entry['position'] . ' ' . $entry['sector']), $q);
            if (!$positionMatch) {
                $occupants = array_values(array_filter($occupants, static fn($p) => str_contains(mb_strtolower((string)$p['full_name']), $q)));
                if (!$occupants) {
                    continue;
                }
            }
        }
        $entry['occupants'] = $occupants;
        $result[] = $entry;
    }
    return $result;
}

/** Whether to show the "add a profile photo" prompt to this user. */
function shouldPromptForPhoto(PDO $pdo, array $user): bool {
    if (($user['role'] ?? '') === 'admin' || (int)($user['id'] ?? 0) <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT profile_image_path, photo_prompt_dismissed_at FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$user['id']]);
    $row = $stmt->fetch();
    return $row && trim((string)$row['profile_image_path']) === '' && $row['photo_prompt_dismissed_at'] === null;
}

/** position => list of names of active people holding it (primary or additional). */
function positionHolderNames(PDO $pdo): array {
    $names = [];
    foreach ($pdo->query("SELECT full_name, position FROM users WHERE is_suspended = 0 AND role <> 'admin' AND position <> '' ORDER BY full_name")->fetchAll() as $row) {
        $names[(string)$row['position']][] = (string)$row['full_name'];
    }
    foreach ($pdo->query("SELECT u.full_name, up.position FROM user_positions up JOIN users u ON u.id = up.user_id AND u.is_suspended = 0 ORDER BY u.full_name")->fetchAll() as $row) {
        $names[(string)$row['position']][] = (string)$row['full_name'];
    }
    return $names;
}

/** The collaborator checkbox grid used by the report forms, with a filled-roles filter. */
function collaboratorPickerHtml(array $positions, array $selected, array $holders): string {
    $filled = count(array_filter($positions, static fn($position) => !empty($holders[$position])));
    $html = '<label class="checkbox-row filled-toggle"><input type="checkbox" data-filled-toggle checked> <span>Show only filled roles (' . $filled . ' of ' . count($positions) . ')</span></label>';
    $html .= '<div class="checkbox-grid collaborator-grid" data-collaborator-grid>';
    foreach ($positions as $position) {
        $people = $holders[$position] ?? [];
        $html .= '<label class="checkbox-row reset-option" data-filled="' . ($people ? '1' : '0') . '">'
            . '<input type="checkbox" name="collaborated_roles[]" value="' . htmlspecialchars($position, ENT_QUOTES, 'UTF-8') . '"' . (in_array($position, $selected, true) ? ' checked' : '') . '>'
            . '<span>' . htmlspecialchars($position, ENT_QUOTES, 'UTF-8')
            . '<small class="holder-names">' . ($people ? htmlspecialchars(implode(', ', $people), ENT_QUOTES, 'UTF-8') : 'Vacant') . '</small></span></label>';
    }
    return $html . '</div>';
}
