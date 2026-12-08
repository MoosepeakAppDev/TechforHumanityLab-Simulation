<?php
// In-app notifications: types, per-user mutes, unread counts, @mentions,
// collaborator tags and report status changes. Delivery to the browser is by
// light polling of public/api/notifications.php (see assets/app.js).

function notificationTypes(): array {
    return [
        'dm' => 'Direct messages',
        'chat' => 'New chat posts in my channels',
        'mention' => '@mentions of me',
        'collaborator' => 'Being tagged as a collaborator on a report',
        'report_status' => 'My reports returned or accepted',
        'reminder' => 'Daily reflection and AAR reminders',
        'general' => 'Other simulation updates',
    ];
}

function notificationTypeLabel(string $type): string {
    return notificationTypes()[$type] ?? 'Update';
}

function userMutedTypes(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare('SELECT type FROM notification_mutes WHERE user_id = ?');
    $stmt->execute([$userId]);
    return array_values(array_intersect($stmt->fetchAll(PDO::FETCH_COLUMN), array_keys(notificationTypes())));
}

function setUserMutedTypes(PDO $pdo, int $userId, array $types): void {
    $types = array_values(array_intersect(array_unique(array_map('strval', $types)), array_keys(notificationTypes())));
    $pdo->prepare('DELETE FROM notification_mutes WHERE user_id = ?')->execute([$userId]);
    $insert = $pdo->prepare('INSERT INTO notification_mutes (user_id, type) VALUES (?, ?)');
    foreach ($types as $type) {
        $insert->execute([$userId, $type]);
    }
}

/**
 * Unread notifications for the bell badge. Muted types are left out of the
 * badge (they stay in the list). DMs are counted separately and always shown.
 */
function unreadNotificationCount(PDO $pdo, int $userId, array $mutedTypes = []): int {
    $sql = "SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0";
    $params = [$userId];
    if ($mutedTypes) {
        $sql .= ' AND type NOT IN (' . implode(',', array_fill(0, count($mutedTypes), '?')) . ')';
        $params = array_merge($params, $mutedTypes);
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/** Unread direct messages. Never affected by mutes: an unread DM always shows a badge. */
function unreadDirectMessageCount(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM private_messages WHERE recipient_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function latestNotificationId(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM notifications WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function userChatChannels(PDO $pdo, array $user): array {
    return array_values(array_filter(array_keys(CHAT_CHANNELS), static fn($channel) => canAccessChatChannelForUser($pdo, $user, $channel)));
}

/**
 * Unread chat posts per channel the user belongs to (excluding their own).
 * The first time a channel is seen, history counts as read so nobody starts
 * with hundreds of unread messages.
 */
function chatUnreadCounts(PDO $pdo, array $user): array {
    $userId = (int)$user['id'];
    $channels = userChatChannels($pdo, $user);
    if (!$channels) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT channel, last_read_id FROM chat_reads WHERE user_id = ?');
    $stmt->execute([$userId]);
    $reads = array_column($stmt->fetchAll(), 'last_read_id', 'channel');
    $missing = array_values(array_diff($channels, array_keys($reads)));
    if ($missing) {
        $max = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM chat_messages')->fetchColumn();
        $insert = $pdo->prepare('INSERT IGNORE INTO chat_reads (user_id, channel, last_read_id) VALUES (?, ?, ?)');
        foreach ($missing as $channel) {
            $insert->execute([$userId, $channel, $max]);
            $reads[$channel] = $max;
        }
    }
    $counts = [];
    $count = $pdo->prepare('SELECT COUNT(*) FROM chat_messages WHERE channel = ? AND id > ? AND (user_id IS NULL OR user_id <> ?)');
    foreach ($channels as $channel) {
        $count->execute([$channel, (int)$reads[$channel], $userId]);
        $counts[$channel] = (int)$count->fetchColumn();
    }
    return $counts;
}

function markChatRead(PDO $pdo, int $userId, string $channel, int $lastId): void {
    if ($lastId <= 0) {
        return;
    }
    $stmt = $pdo->prepare('INSERT INTO chat_reads (user_id, channel, last_read_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE last_read_id = GREATEST(last_read_id, VALUES(last_read_id))');
    $stmt->execute([$userId, $channel, $lastId]);
    if ($stmt->rowCount() > 0) {
        bumpUserChanges([$userId]); // chat badge changed for this user's other tabs
    }
}

/** New chat posts (for toasts) in the user's channels since $sinceId, newest last. */
function newChatPostsForUser(PDO $pdo, array $user, int $sinceId, int $limit = 5): array {
    $channels = userChatChannels($pdo, $user);
    if (!$channels || $sinceId < 0) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($channels), '?'));
    $stmt = $pdo->prepare("SELECT id, channel, sender_name, message FROM chat_messages WHERE id > ? AND channel IN ($placeholders) AND (user_id IS NULL OR user_id <> ?) ORDER BY id DESC LIMIT " . max(1, $limit));
    $stmt->execute(array_merge([$sinceId], $channels, [(int)$user['id']]));
    return array_reverse($stmt->fetchAll());
}

/**
 * Users mentioned in $text as @Full Name, @Position (e.g. @Mayor) or a unique
 * @FirstName. Matching is case-insensitive and needs a non-letter after the name.
 */
function findMentionedUsers(PDO $pdo, string $text, int $excludeUserId = 0): array {
    if (strpos($text, '@') === false) {
        return [];
    }
    $users = $pdo->query('SELECT id, full_name, position, role FROM users WHERE is_suspended = 0')->fetchAll();
    $extraPositions = [];
    if (migrationTableExists($pdo, 'user_positions')) {
        foreach ($pdo->query('SELECT user_id, position FROM user_positions')->fetchAll() as $row) {
            $extraPositions[(int)$row['user_id']][] = $row['position'];
        }
    }
    $firstNames = [];
    foreach ($users as $user) {
        $first = strtolower(strtok(trim((string)$user['full_name']), ' ') ?: '');
        if ($first !== '') {
            $firstNames[$first] = ($firstNames[$first] ?? 0) + 1;
        }
    }
    $matches = static function (string $name) use ($text): bool {
        $name = trim($name);
        return $name !== '' && preg_match('/@' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1;
    };
    $mentioned = [];
    foreach ($users as $user) {
        $id = (int)$user['id'];
        if ($id === $excludeUserId) {
            continue;
        }
        $first = strtolower(strtok(trim((string)$user['full_name']), ' ') ?: '');
        $names = array_merge([(string)$user['full_name'], (string)$user['position']], $extraPositions[$id] ?? []);
        if (($firstNames[$first] ?? 0) === 1) {
            $names[] = $first;
        }
        foreach ($names as $name) {
            if ($matches($name)) {
                $mentioned[$id] = $user;
                break;
            }
        }
    }
    return array_values($mentioned);
}

/** Sends a 'mention' notification to everyone @mentioned in $text. Returns their ids. */
function notifyMentions(PDO $pdo, array $sender, string $text, string $where, string $url): array {
    $ids = [];
    foreach (findMentionedUsers($pdo, $text, (int)$sender['id']) as $mentioned) {
        $ids[] = (int)$mentioned['id'];
    }
    $excerpt = mb_strimwidth($text, 0, 140, '…');
    notifyUsers($pdo, $ids, $sender['full_name'] . ' mentioned you in ' . $where, $excerpt, $url, 'mention');
    return $ids;
}

function reportCollaboratorIds(PDO $pdo, int $reportId): array {
    $stmt = $pdo->prepare('SELECT user_id FROM report_collaborators WHERE report_id = ?');
    $stmt->execute([$reportId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Users currently holding any of the given positions (primary or additional). */
function userIdsHoldingPositions(PDO $pdo, array $positions): array {
    $positions = array_values(array_filter(array_map('trim', $positions)));
    if (!$positions) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($positions), '?'));
    $stmt = $pdo->prepare("SELECT id, position FROM users WHERE is_suspended = 0 AND position IN ($placeholders)");
    $stmt->execute($positions);
    $holders = [];
    foreach ($stmt->fetchAll() as $row) {
        $holders[(int)$row['id']] = $row['position'];
    }
    if (migrationTableExists($pdo, 'user_positions')) {
        $stmt = $pdo->prepare("SELECT up.user_id, up.position FROM user_positions up JOIN users u ON u.id = up.user_id AND u.is_suspended = 0 WHERE up.position IN ($placeholders)");
        $stmt->execute($positions);
        foreach ($stmt->fetchAll() as $row) {
            $holders[(int)$row['user_id']] ??= $row['position'];
        }
    }
    return $holders;
}

/**
 * Keeps report_collaborators in step with the report's tagged positions and
 * notifies anyone newly tagged. People tagged directly (from the directory)
 * stay tagged until removed explicitly. Returns newly notified user ids.
 */
function syncReportCollaborators(PDO $pdo, int $reportId, array $actor): array {
    $stmt = $pdo->prepare('SELECT id, title, user_id, collaborated_roles FROM reports WHERE id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report) {
        return [];
    }
    $authorId = (int)($report['user_id'] ?? 0);
    $positions = array_filter(array_map('trim', explode(';', (string)($report['collaborated_roles'] ?? ''))));
    $holders = userIdsHoldingPositions($pdo, $positions);
    unset($holders[$authorId]);

    $existing = $pdo->prepare('SELECT user_id, source FROM report_collaborators WHERE report_id = ?');
    $existing->execute([$reportId]);
    $current = array_column($existing->fetchAll(), 'source', 'user_id');

    $insert = $pdo->prepare('INSERT IGNORE INTO report_collaborators (report_id, user_id, position, source, added_by_user_id) VALUES (?, ?, ?, ?, ?)');
    foreach ($holders as $userId => $position) {
        if (!isset($current[$userId])) {
            $insert->execute([$reportId, $userId, $position, 'position', (int)($actor['id'] ?? 0) ?: null]);
        }
    }
    $remove = $pdo->prepare("DELETE FROM report_collaborators WHERE report_id = ? AND user_id = ? AND source = 'position'");
    foreach ($current as $userId => $source) {
        if ($source === 'position' && !isset($holders[(int)$userId])) {
            $remove->execute([$reportId, (int)$userId]);
        }
    }
    return notifyNewCollaborators($pdo, $reportId, (string)$report['title'], $actor);
}

/** Tags one person on a report directly (e.g. from the personnel directory). */
function addDirectReportCollaborator(PDO $pdo, int $reportId, int $userId, array $actor): bool {
    $stmt = $pdo->prepare('SELECT title, user_id FROM reports WHERE id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report || (int)$report['user_id'] === $userId) {
        return false;
    }
    $position = $pdo->prepare('SELECT position FROM users WHERE id = ? AND is_suspended = 0');
    $position->execute([$userId]);
    $positionName = $position->fetchColumn();
    if ($positionName === false) {
        return false;
    }
    $pdo->prepare("INSERT INTO report_collaborators (report_id, user_id, position, source, added_by_user_id) VALUES (?, ?, ?, 'direct', ?) ON DUPLICATE KEY UPDATE source = 'direct'")
        ->execute([$reportId, $userId, (string)$positionName ?: null, (int)($actor['id'] ?? 0) ?: null]);
    notifyNewCollaborators($pdo, $reportId, (string)$report['title'], $actor);
    return true;
}

function notifyNewCollaborators(PDO $pdo, int $reportId, string $title, array $actor): array {
    $pending = $pdo->prepare('SELECT user_id FROM report_collaborators WHERE report_id = ? AND notified_at IS NULL');
    $pending->execute([$reportId]);
    $ids = array_map('intval', $pending->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        notifyUsers($pdo, $ids, ($actor['full_name'] ?? 'Someone') . ' tagged you on a report', $title, 'public/report_view.php?id=' . $reportId, 'collaborator');
        $pdo->prepare('UPDATE report_collaborators SET notified_at = NOW() WHERE report_id = ? AND notified_at IS NULL')->execute([$reportId]);
    }
    return $ids;
}

/** Tells the author and every collaborator that a reviewer changed the status. */
function notifyReportStatusChange(PDO $pdo, int $reportId, string $status, string $reportTitle, ?string $detail = null): void {
    $recipients = array_unique(array_merge(reportOwnerIds($pdo, $reportId), reportCollaboratorIds($pdo, $reportId)));
    if ($status === 'needs_revision') {
        $title = 'Red team returned a report for revision';
        $body = $reportTitle . ' needs revision before it can be accepted.';
    } elseif (in_array($status, ['accepted', 'finalized'], true)) {
        $title = 'Report ' . strtolower(reportStatusLabel($status));
        $body = $reportTitle . ' is now ' . reportStatusLabel($status) . '.';
    } else {
        $title = 'Your report was reviewed';
        $body = $reportTitle . ' is now ' . reportStatusLabel($status) . '.';
    }
    if ($detail !== null && trim($detail) !== '') {
        $body .= ' ' . mb_strimwidth(trim($detail), 0, 200, '…');
    }
    notifyUsers($pdo, $recipients, $title, $body, 'public/report_view.php?id=' . $reportId, 'report_status');
}

/** Roles that write the daily reflection and the final AAR. */
function reflectionParticipantRoles(): array {
    return ['student', 'red_team'];
}

/**
 * Reminds participants that today's reflection (and on Day 5 the AAR) is open.
 * Sent once per simulation day, when the day starts.
 */
function sendDailySubmissionReminders(PDO $pdo, int $day): void {
    $day = max(1, min(5, $day));
    $sentKey = 'submission_reminders_sent_day_' . $day;
    if (getSimulationSetting($pdo, $sentKey, '0') === '1') {
        return;
    }
    setSimulationSetting($pdo, $sentKey, '1');
    $roles = reflectionParticipantRoles();
    notifyRoles($pdo, $roles, 'Day ' . $day . ' reflection is open', dailyReflectionPrompt(), 'public/reflection.php', null, 'reminder');
    if ($day === 5) {
        notifyRoles($pdo, $roles, 'After Action Report (AAR) is due today', 'Draft and submit your After Action Report before the end of Day 5.', 'public/submit_report.php?aar=1', null, 'reminder');
    }
}
