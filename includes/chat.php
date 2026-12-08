<?php
// Chat helpers shared by the chat page and its JSON feed.

function chatRoleBadge(?string $role): array {
    if ($role === 'admin') {
        return ['class' => 'dispatch-role-admin', 'label' => 'Command', 'icon' => '⌘'];
    }
    if ($role === 'red_team') {
        return ['class' => 'dispatch-role-red', 'label' => 'Red Team', 'icon' => '⚠'];
    }
    return ['class' => 'dispatch-role-student', 'label' => 'Field Unit', 'icon' => '◉'];
}

/**
 * Messages for a channel. With $afterId: only newer messages (polling). With
 * $beforeId: the page of older messages. Returned oldest first.
 */
function chatMessages(PDO $pdo, string $channel, int $afterId = 0, int $beforeId = 0, int $limit = 30, ?int $injectId = null): array {
    $limit = max(1, min(100, $limit));
    $where = ['cm.channel = ?'];
    $params = [$channel];
    if ($injectId !== null) {
        $where[] = 'cm.inject_id = ?';
        $params[] = $injectId;
    }
    if ($afterId > 0) {
        $where[] = 'cm.id > ?';
        $params[] = $afterId;
    }
    if ($beforeId > 0) {
        $where[] = 'cm.id < ?';
        $params[] = $beforeId;
    }
    $order = $afterId > 0 ? 'ASC' : 'DESC';
    $stmt = $pdo->prepare('SELECT cm.id, cm.sender_name, cm.message, cm.channel, cm.created_at, cm.user_id, COALESCE(u.role, (SELECT legacy_user.role FROM users legacy_user WHERE legacy_user.full_name = cm.sender_name ORDER BY legacy_user.id ASC LIMIT 1)) AS role FROM chat_messages cm LEFT JOIN users u ON u.id = cm.user_id WHERE ' . implode(' AND ', $where) . " ORDER BY cm.id $order LIMIT $limit");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    return $order === 'DESC' ? array_reverse($rows) : $rows;
}

function chatMessageForJson(array $row): array {
    $badge = chatRoleBadge($row['role'] ?? null);
    return [
        'id' => (int)$row['id'],
        'sender' => (string)$row['sender_name'],
        'message' => (string)$row['message'],
        'created_at' => (string)$row['created_at'],
        'channel_label' => CHAT_CHANNELS[$row['channel']] ?? ($row['channel'] === 'incident' ? 'Incident thread' : (string)$row['channel']),
        'role_class' => $badge['class'],
        'role_label' => $badge['label'],
        'role_icon' => $badge['icon'],
    ];
}

/** Incident threads are open to anyone who may view the incident. */
function canAccessIncidentThread(PDO $pdo, array $user, int $injectId): bool {
    $isStaff = in_array($user['role'] ?? '', ['admin', 'red_team'], true);
    $day = ($user['role'] ?? '') === 'admin' ? 5 : getCurrentSimulationDay($pdo);
    return releasedInject($pdo, $injectId, $day, $isStaff) !== null;
}

/** People following an incident thread: required-role holders and earlier posters. */
function incidentThreadFollowers(PDO $pdo, int $injectId): array {
    $stmt = $pdo->prepare('SELECT required_positions FROM map_injects WHERE id = ?');
    $stmt->execute([$injectId]);
    $required = injectRequiredPositions(['required_positions' => (string)$stmt->fetchColumn()]);
    $ids = array_keys(userIdsHoldingPositions($pdo, $required));
    $posters = $pdo->prepare("SELECT DISTINCT user_id FROM chat_messages WHERE channel = 'incident' AND inject_id = ? AND user_id IS NOT NULL");
    $posters->execute([$injectId]);
    return array_values(array_unique(array_merge($ids, array_map('intval', $posters->fetchAll(PDO::FETCH_COLUMN)))));
}
