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
    $injectId = null;
    if ($channel === 'incident') {
        // Incident thread on incident.php.
        $injectId = (int)($_POST['inject_id'] ?? 0);
        if (!canAccessIncidentThread($pdo, $user, $injectId)) {
            http_response_code(403);
            exit('This incident thread is not available.');
        }
    } elseif (!array_key_exists($channel, CHAT_CHANNELS) || !canAccessChatChannelForUser($pdo, $user, $channel)) {
        $channel = 'all';
    }
    $returnUrl = $injectId !== null ? 'public/incident.php?id=' . $injectId . '#incident-chat' : 'public/chat.php?channel=' . urlencode($channel);
    $lockMessage = simulationWriteLockMessage($pdo, $user, 'chat');
    if (!consumeFormNonce('chat', $postedMessageNonce)) {
        $_SESSION['flash_error'] = 'That chat message was already submitted. Please enter a new message before sending again.';
    } elseif ($lockMessage !== null) {
        $_SESSION['flash_error'] = $lockMessage;
    } elseif ($message !== '') {
        $duplicateStmt = $pdo->prepare('SELECT id FROM chat_messages WHERE user_id = ? AND channel = ? AND message = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 8 SECOND) LIMIT 1');
        $duplicateStmt->execute([(int)$user['id'], $channel, $message]);
        if ($duplicateStmt->fetchColumn()) {
            header('Location: ' . appUrl($returnUrl));
            exit;
        }
        if ($injectId !== null) {
            $followers = incidentThreadFollowers($pdo, $injectId);
            $stmt = $pdo->prepare('INSERT INTO chat_messages (sender_name, message, user_id, channel, inject_id) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$user['full_name'], $message, $user['id'], $channel, $injectId]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO chat_messages (sender_name, message, user_id, channel) VALUES (?, ?, ?, ?)');
            $stmt->execute([$user['full_name'], $message, $user['id'], $channel]);
        }
        $chatMessageId = (int)$pdo->lastInsertId();
        bumpChangeScopes([chatChangeScope($channel, $injectId)]);
        awardPoint($pdo, $user, 'chat_message', $chatMessageId);
        if ($injectId !== null) {
            $titleStmt = $pdo->prepare('SELECT title FROM map_injects WHERE id = ?');
            $titleStmt->execute([$injectId]);
            $incidentTitle = (string)$titleStmt->fetchColumn();
            $mentioned = notifyMentions($pdo, $user, $message, 'the ' . $incidentTitle . ' incident thread', $returnUrl);
            $followers = array_diff($followers, $mentioned, [(int)$user['id']]);
            notifyUsers($pdo, $followers, 'New message on incident: ' . $incidentTitle, $user['full_name'] . ': ' . mb_strimwidth($message, 0, 140, '…'), $returnUrl, 'chat');
        } else {
            notifyMentions($pdo, $user, $message, 'chat (' . (CHAT_CHANNELS[$channel] ?? $channel) . ')', 'public/chat.php?channel=' . $channel);
        }
        logActivity($pdo, 'chat_message', 'Chat update posted in ' . (CHAT_CHANNELS[$channel] ?? ($injectId !== null ? 'incident thread' : $channel)), $message, $user, $returnUrl);
    }
}

require_once __DIR__ . '/../includes/url.php';
header('Location: ' . appUrl($returnUrl ?? 'public/chat.php?channel=' . urlencode($channel ?? 'all')));
exit;
