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
    $expectedMessageNonce = (string)($_SESSION['chat_form_nonce'] ?? '');
    if (!array_key_exists($channel, CHAT_CHANNELS) || !canAccessChatChannelForUser($pdo, $user, $channel)) {
        $channel = 'all';
    }
    $lockMessage = simulationWriteLockMessage($pdo, $user, 'chat');
    if ($expectedMessageNonce === '' || !hash_equals($expectedMessageNonce, $postedMessageNonce)) {
        $_SESSION['flash_error'] = 'That chat message was already submitted. Please enter a new message before sending again.';
    } elseif ($lockMessage !== null) {
        $_SESSION['flash_error'] = $lockMessage;
    } elseif ($message !== '') {
        $duplicateStmt = $pdo->prepare('SELECT id FROM chat_messages WHERE user_id = ? AND channel = ? AND message = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 8 SECOND) LIMIT 1');
        $duplicateStmt->execute([(int)$user['id'], $channel, $message]);
        if ($duplicateStmt->fetchColumn()) {
            $_SESSION['chat_form_nonce'] = bin2hex(random_bytes(16));
            header('Location: ' . appUrl('public/chat.php?channel=' . urlencode($channel)));
            exit;
        }
        $_SESSION['chat_form_nonce'] = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare('INSERT INTO chat_messages (sender_name, message, user_id, channel) VALUES (?, ?, ?, ?)');
        $stmt->execute([$user['full_name'], $message, $user['id'], $channel]);
        awardPoint($pdo, $user, 'chat_message', (int)$pdo->lastInsertId());
        logActivity($pdo, 'chat_message', 'Chat update posted in ' . (CHAT_CHANNELS[$channel] ?? $channel), $message, $user, 'public/chat.php?channel=' . $channel);
    }
}

require_once __DIR__ . '/../includes/url.php';
header('Location: ' . appUrl('public/chat.php?channel=' . urlencode($channel ?? 'all')));
exit;
