<?php
// Report domain helpers shared by the submit/edit/view pages.

function newSubmissionToken(): string {
    return bin2hex(random_bytes(16));
}

function validSubmissionToken($token): ?string {
    $token = (string)$token;
    return preg_match('/^[a-f0-9]{32}$/', $token) ? $token : null;
}

function reportBySubmissionToken(PDO $pdo, string $token): ?array {
    $stmt = $pdo->prepare('SELECT * FROM reports WHERE submission_token = ? LIMIT 1');
    $stmt->execute([$token]);
    return $stmt->fetch() ?: null;
}

/** A non-draft report by the same user with the same title and body, created recently. */
function recentIdenticalReport(PDO $pdo, int $userId, string $title, string $body, string $reportType, int $minutes = 10): ?array {
    $stmt = $pdo->prepare("SELECT * FROM reports WHERE user_id = ? AND title = ? AND body = ? AND report_type = ? AND status <> 'draft' AND created_at >= DATE_SUB(NOW(), INTERVAL " . max(1, $minutes) . " MINUTE) ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId, $title, $body, $reportType]);
    return $stmt->fetch() ?: null;
}

/**
 * An already-submitted incident report for any of the given incidents on which
 * the user is the author or a tagged collaborator. Used to stop two
 * collaborators from both filing the same report.
 */
function existingIncidentReportForUser(PDO $pdo, array $user, array $injectIds, int $excludeReportId = 0): ?array {
    $injectIds = array_values(array_unique(array_filter(array_map('intval', $injectIds), static fn($id) => $id > 0)));
    if (!$injectIds) {
        return null;
    }
    $placeholders = implode(',', array_fill(0, count($injectIds), '?'));
    [$participantSql, $participantParams] = reportParticipantCondition($pdo, $user, 'r');
    $sql = "SELECT r.* FROM reports r JOIN report_inject_links ril ON ril.report_id = r.id
        WHERE ril.inject_id IN ($placeholders) AND r.report_type = 'incident' AND r.status <> 'draft' AND r.id <> ?
        AND ($participantSql) ORDER BY r.created_at ASC LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge($injectIds, [$excludeReportId], $participantParams));
    return $stmt->fetch() ?: null;
}

/**
 * SQL condition (and params) matching reports the user authored or is tagged on.
 * Ownership is by user id only; matching by display name leaked reports between
 * accounts that share a name.
 */
function reportParticipantCondition(PDO $pdo, array $user, string $alias = 'reports'): array {
    $userId = (int)($user['id'] ?? 0);
    $conditions = ["$alias.user_id = ?"];
    $params = [$userId];
    if (migrationTableExists($pdo, 'report_collaborators')) {
        $conditions[] = "EXISTS (SELECT 1 FROM report_collaborators rc WHERE rc.report_id = $alias.id AND rc.user_id = ?)";
        $params[] = $userId;
    } else {
        foreach (userPositionNames($pdo, $user) as $position) {
            $conditions[] = "CONCAT('; ', COALESCE($alias.collaborated_roles, ''), '; ') LIKE ?";
            $params[] = '%; ' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $position) . '; %';
        }
    }
    return [implode(' OR ', $conditions), $params];
}

/** The user's simulation positions: primary first, then any additional ones. */
function userPositionNames(PDO $pdo, array $user): array {
    static $cache = [];
    $userId = (int)($user['id'] ?? 0);
    $primary = trim((string)($user['position'] ?? ''));
    $cacheKey = $userId . '|' . $primary;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    $positions = $primary !== '' ? [$primary] : [];
    if ($userId > 0 && migrationTableExists($pdo, 'user_positions')) {
        $stmt = $pdo->prepare('SELECT position FROM user_positions WHERE user_id = ? ORDER BY position ASC');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $position) {
            if (!in_array($position, $positions, true)) {
                $positions[] = (string)$position;
            }
        }
    }
    return $cache[$cacheKey] = $positions;
}

function isRedTeamPosition(PDO $pdo, string $position): bool {
    return stripos(trim($position), 'Red Team') === 0 || positionSectorChannel($pdo, $position) === 'red_team_ops';
}

/**
 * Positions the user can file incident reports for. Students: all of theirs.
 * Red team: only agency/sector positions they also hold (not "Red Team N").
 * Admins: their own positions, or none required.
 */
function userAgencyPositions(PDO $pdo, array $user): array {
    return array_values(array_filter(userPositionNames($pdo, $user), static fn($position) => !isRedTeamPosition($pdo, $position)));
}

function canSubmitIncidentReports(PDO $pdo, array $user): bool {
    $role = (string)($user['role'] ?? '');
    if (in_array($role, ['student', 'admin'], true)) {
        return true;
    }
    return $role === 'red_team' && userAgencyPositions($pdo, $user) !== [];
}

/** Replaces a user's additional positions (the primary stays in users.position). */
function setUserAdditionalPositions(PDO $pdo, int $userId, string $primary, array $positions): void {
    $valid = simulationPositions($pdo);
    $positions = array_values(array_unique(array_filter(array_map('trim', $positions), static fn($p) => $p !== '' && $p !== $primary && in_array($p, $valid, true))));
    $pdo->prepare('DELETE FROM user_positions WHERE user_id = ?')->execute([$userId]);
    $insert = $pdo->prepare('INSERT INTO user_positions (user_id, position) VALUES (?, ?)');
    foreach ($positions as $position) {
        $insert->execute([$userId, $position]);
    }
}

/** True when saving the edit form would not change anything about the report. */
function reportEditIsNoop(PDO $pdo, array $report, string $title, string $body, string $collaboratedRolesText, string $nextStatus, array $newsIds, array $injectIds): bool {
    if ($title !== (string)$report['title'] || $body !== (string)$report['body']
        || $collaboratedRolesText !== (string)($report['collaborated_roles'] ?? '') || $nextStatus !== (string)$report['status']) {
        return false;
    }
    $normalize = static function (array $ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
        sort($ids);
        return $ids;
    };
    $current = selectedReportEvidence($pdo, (int)$report['id']);
    return $normalize($current['news']) === $normalize($newsIds) && $normalize($current['injects']) === $normalize($injectIds);
}
