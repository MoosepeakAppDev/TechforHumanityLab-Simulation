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
        FROM users u WHERE u.is_suspended = 0 AND u.role <> \'admin\' ORDER BY u.full_name ASC');
    $stmt->execute([$today]);
    $people = [];
    foreach ($stmt->fetchAll() as $row) {
        $row['presence'] = (int)$row['active_now'] === 1 ? 'active' : ((int)$row['present_today'] === 1 ? 'today' : 'away');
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
