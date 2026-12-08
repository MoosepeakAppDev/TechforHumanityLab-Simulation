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

/** The user's simulation positions (primary first). */
function userPositionNames(PDO $pdo, array $user): array {
    $positions = [];
    $primary = trim((string)($user['position'] ?? ''));
    if ($primary !== '') {
        $positions[] = $primary;
    }
    return $positions;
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
