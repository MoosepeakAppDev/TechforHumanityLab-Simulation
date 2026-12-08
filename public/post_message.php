<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $message = trim($_POST['message'] ?? '');
    $channel = $_POST['channel'] ?? 'all';
    $postedMessageNonce = (string)($_POST['message_nonce'] ?? '');
    if (!array_key_exists($channel, CHAT_CHANNELS) || !canAccessChatChannelForUser($pdo, $user, $channel)) {
        $channel = 'all';
    }
    $lockMessage = simulationWriteLockMessage($pdo, $user, 'chat');
    if (!consumeFormNonce('chat', $postedMessageNonce)) {
        $_SESSION['flash_error'] = 'That chat message was already submitted. Please enter a new message before sending again.';
    } elseif ($lockMessage !== null) {
        $_SESSION['flash_error'] = $lockMessage;
    } elseif ($message !== '') {
        $duplicateStmt = $pdo->prepare('SELECT id FROM chat_messages WHERE user_id = ? AND channel = ? AND message = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 8 SECOND) LIMIT 1');
        $duplicateStmt->execute([(int)$user['id'], $channel, $message]);
        if ($duplicateStmt->fetchColumn()) {
            header('Location: ' . appUrl('public/chat.php?channel=' . urlencode($channel)));
            exit;
        }
        $stmt = $pdo->prepare('INSERT INTO chat_messages (sender_name, message, user_id, channel) VALUES (?, ?, ?, ?)');
        $stmt->execute([$user['full_name'], $message, $user['id'], $channel]);
        $chatMessageId = (int)$pdo->lastInsertId();
        awardPoint($pdo, $user, 'chat_message', $chatMessageId);
        notifyMentions($pdo, $user, $message, 'chat (' . (CHAT_CHANNELS[$channel] ?? $channel) . ')', 'public/chat.php?channel=' . $channel);
        logActivity($pdo, 'chat_message', 'Chat update posted in ' . (CHAT_CHANNELS[$channel] ?? $channel), $message, $user, 'public/chat.php?channel=' . $channel);
    }
}

require_once __DIR__ . '/../includes/url.php';
header('Location: ' . appUrl('public/chat.php?channel=' . urlencode($channel ?? 'all')));
exit;
