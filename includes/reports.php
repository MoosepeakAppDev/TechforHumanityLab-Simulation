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

/** Feature flag: tagged collaborators may edit incident reports. Off by default. */
function collaborativeEditingEnabled(PDO $pdo): bool {
    return getSimulationSetting($pdo, 'feature_collaborative_editing', '0') === '1';
}

/**
 * Whether $user may edit $report: always the author; with collaborative
 * editing on, also tagged collaborators of incident reports (never AARs,
 * which are individual).
 */
function canEditReport(PDO $pdo, array $user, array $report): bool {
    if (($report['status'] ?? '') === 'finalized') {
        return false;
    }
    $userId = (int)($user['id'] ?? 0);
    if ((int)($report['user_id'] ?? 0) === $userId || (empty($report['user_id']) && (string)($report['submitted_by_name'] ?? '') === (string)($user['full_name'] ?? ''))) {
        return true;
    }
    if (!collaborativeEditingEnabled($pdo) || ($report['report_type'] ?? 'incident') !== 'incident' || !canSubmitIncidentReports($pdo, $user)) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM report_collaborators WHERE report_id = ? AND user_id = ?');
    $stmt->execute([(int)$report['id'], $userId]);
    return (int)$stmt->fetchColumn() > 0;
}

/** Fingerprint of the editable content, used to detect edits made by someone else meanwhile. */
function reportContentHash(array $report): string {
    return sha1(implode("\x1f", [(string)$report['title'], (string)$report['body'], (string)($report['collaborated_roles'] ?? ''), (string)$report['status']]));
}

/** Records that $user has the edit page open and returns others editing right now. */
function touchReportEditSession(PDO $pdo, int $reportId, array $user): array {
    $pdo->prepare('INSERT INTO report_edit_sessions (report_id, user_id, user_name, last_seen_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE user_name = VALUES(user_name), last_seen_at = NOW()')
        ->execute([$reportId, (int)$user['id'], (string)$user['full_name']]);
    $pdo->prepare('DELETE FROM report_edit_sessions WHERE last_seen_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)')->execute();
    return activeReportEditors($pdo, $reportId, (int)$user['id']);
}

function activeReportEditors(PDO $pdo, int $reportId, int $excludeUserId): array {
    $stmt = $pdo->prepare('SELECT user_id, user_name FROM report_edit_sessions WHERE report_id = ? AND user_id <> ? AND last_seen_at >= DATE_SUB(NOW(), INTERVAL 45 SECOND) ORDER BY user_name');
    $stmt->execute([$reportId, $excludeUserId]);
    return $stmt->fetchAll();
}

/**
 * Renders report text with a small, safe formatting subset:
 *   **bold**, _italic_, "## " headings, "- " bullets, "1. " numbered lists,
 *   blank lines between paragraphs.
 * Everything is HTML-escaped first, so no markup from the text can run.
 * Plain text (older reports) renders exactly as before, with line breaks.
 */
function renderReportText(?string $text): string {
    $text = str_replace(["\r\n", "\r"], "\n", (string)$text);
    $inline = static function (string $line): string {
        $line = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
        $line = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $line);
        return preg_replace('/(?<![\w*])_(?=\S)(.+?)(?<=\S)_(?![\w*])/u', '<em>$1</em>', $line);
    };
    $html = '';
    $paragraph = [];
    $list = null;
    $flushParagraph = static function () use (&$paragraph, &$html, $inline): void {
        if ($paragraph) {
            $html .= '<p>' . implode('<br>', array_map($inline, $paragraph)) . '</p>';
            $paragraph = [];
        }
    };
    $closeList = static function () use (&$list, &$html): void {
        if ($list !== null) {
            $html .= '</' . $list . '>';
            $list = null;
        }
    };
    foreach (explode("\n", $text) as $line) {
        if (preg_match('/^\s*#{2,3}\s+(.+)$/u', $line, $m)) {
            $flushParagraph();
            $closeList();
            $html .= '<h4>' . $inline(trim($m[1])) . '</h4>';
        } elseif (preg_match('/^\s*[-*•]\s+(.+)$/u', $line, $m) || preg_match('/^\s*\d+[.)]\s+(.+)$/u', $line, $n)) {
            $flushParagraph();
            $type = isset($m[1]) ? 'ul' : 'ol';
            if ($list !== $type) {
                $closeList();
                $html .= '<' . $type . '>';
                $list = $type;
            }
            $html .= '<li>' . $inline(trim($m[1] ?? $n[1])) . '</li>';
            $m = $n = [];
        } elseif (trim($line) === '') {
            $flushParagraph();
            $closeList();
        } else {
            $closeList();
            $paragraph[] = $line;
        }
    }
    $flushParagraph();
    $closeList();
    return '<div class="report-text">' . $html . '</div>';
}

/** Report text with formatting markers removed (for short excerpts). */
function plainReportText(?string $text): string {
    $text = preg_replace('/^\s*#{2,3}\s+/mu', '', (string)$text);
    $text = preg_replace('/^\s*([-*•]|\d+[.)])\s+/mu', '• ', $text);
    return str_replace(['**'], '', preg_replace('/(?<![\w*])_(?=\S)(.+?)(?<=\S)_(?![\w*])/u', '$1', $text));
}

/**
 * Reviewer permission, kept separate from submitter permission: admins can
 * review anything; red team members can review anyone's work except their own
 * (their own reflections, AARs or agency reports go to another reviewer).
 */
/** Whether a report is a red team member's AAR, which only instructors review. */
function isRedTeamAar(array $report): bool {
    return ($report['report_type'] ?? '') === 'aar' && ($report['author_role'] ?? '') === 'red_team';
}

/**
 * Why $user may not review $report, or null when they may. $report needs
 * user_id, report_type and author_role (see reviewContextForReport()).
 * Instructors review everything; red team reviews other people's work
 * except red team AARs, which go to instructors only.
 */
function reviewRefusalReason(array $user, array $report): ?string {
    $role = $user['role'] ?? '';
    if ($role === 'admin') {
        return null;
    }
    if ($role !== 'red_team') {
        return 'Only reviewers can review reports.';
    }
    if ((int)($report['user_id'] ?? 0) === (int)($user['id'] ?? 0)) {
        return 'You cannot review your own submission. An instructor will review it.';
    }
    if (!array_key_exists('author_role', $report) || isRedTeamAar($report)) {
        return 'Red team AARs are reviewed by instructors only.';
    }
    return null;
}

function canReviewReport(array $user, array $report): bool {
    return reviewRefusalReason($user, $report) === null;
}

/** user_id, report_type and author_role for one report ([] if missing). */
function reviewContextForReport(PDO $pdo, int $reportId): array {
    $stmt = $pdo->prepare('SELECT r.user_id, r.report_type, u.role AS author_role FROM reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    return $stmt->fetch() ?: [];
}
