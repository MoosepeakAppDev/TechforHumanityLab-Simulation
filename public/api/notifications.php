<?php
// Notification feed polled by every signed-in page (assets/app.js).
//
// GET  ?since=N&chat_since=M[&list=1]
//   -> counts for the header badges, notifications newer than N and chat posts
//      newer than M (for toasts), and with list=1 the latest 10 for the dropdown.
// POST action=mark_read&id=N | action=mark_all | action=mute&types[]=...
require __DIR__ . '/../../includes/api.php';

[$pdo, $user] = apiBootstrap();
$userId = (int)$user['id'];

$present = static function (array $row): array {
    return [
        'id' => (int)$row['id'],
        'type' => (string)($row['type'] ?? 'general'),
        'type_label' => notificationTypeLabel((string)($row['type'] ?? 'general')),
        'title' => (string)$row['title'],
        'body' => (string)($row['body'] ?? ''),
        'url' => appUrl('public/notifications.php?open=' . (int)$row['id']),
        'is_read' => (int)$row['is_read'] === 1,
        'created_at' => (string)$row['created_at'],
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    apiVerifyCsrf();
    apiReleaseSession();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'mark_read') {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')->execute([(int)($_POST['id'] ?? 0), $userId]);
    } elseif ($action === 'mark_all') {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0')->execute([$userId]);
    } elseif ($action === 'mute') {
        setUserMutedTypes($pdo, $userId, (array)($_POST['types'] ?? []));
    } else {
        apiJson(['error' => 'bad_action'], 400);
    }
    bumpUserChanges([$userId]); // other open tabs refresh their badges
    $muted = userMutedTypes($pdo, $userId);
    apiJson(['ok' => true, 'unread' => unreadNotificationCount($pdo, $userId, $muted), 'unread_dm' => unreadDirectMessageCount($pdo, $userId), 'muted' => $muted]);
}

$csrf = csrfToken();
storeUserChangeScopes($pdo, $user); // refreshed in case the user's channels changed
apiReleaseSession();
$muted = userMutedTypes($pdo, $userId);
$since = isset($_GET['since']) ? max(0, (int)$_GET['since']) : null;
$chatSince = isset($_GET['chat_since']) ? max(0, (int)$_GET['chat_since']) : null;
$chatMuted = in_array('chat', $muted, true);

$items = [];
if ($since !== null) {
    $stmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? AND id > ? ORDER BY id ASC LIMIT 10');
    $stmt->execute([$userId, $since]);
    $items = array_map($present, $stmt->fetchAll());
}
$chatItems = [];
if (!$chatMuted && $chatSince !== null) {
    foreach (newChatPostsForUser($pdo, $user, $chatSince) as $row) {
        $chatItems[] = [
            'id' => (int)$row['id'],
            'channel' => (string)$row['channel'],
            'channel_label' => CHAT_CHANNELS[$row['channel']] ?? (string)$row['channel'],
            'sender' => (string)$row['sender_name'],
            'message' => mb_strimwidth((string)$row['message'], 0, 140, '…'),
            'url' => appUrl('public/chat.php?channel=' . urlencode((string)$row['channel'])),
        ];
    }
}
$chatUnread = $chatMuted ? [] : chatUnreadCounts($pdo, $user);
$response = [
    'unread' => unreadNotificationCount($pdo, $userId, $muted),
    'unread_dm' => unreadDirectMessageCount($pdo, $userId),
    'chat_unread' => $chatUnread,
    'chat_unread_total' => array_sum($chatUnread),
    'muted' => $muted,
    'items' => $items,
    'chat_items' => $chatItems,
    'latest_id' => latestNotificationId($pdo, $userId),
    'latest_chat_id' => (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM chat_messages')->fetchColumn(),
    'csrf' => $csrf,
];
if (!empty($_GET['list'])) {
    $stmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY is_read ASC, id DESC LIMIT 10');
    $stmt->execute([$userId]);
    $response['list'] = array_map($present, $stmt->fetchAll());
}
apiJson($response);
