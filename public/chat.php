<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$userDefaultChannel = userSectorChannel($pdo, $user);
$requestedChannel = $_GET['channel'] ?? (($user['role'] ?? '') === 'student' ? $userDefaultChannel : 'all');
$channel = array_key_exists($requestedChannel, CHAT_CHANNELS) && canAccessChatChannelForUser($pdo, $user, $requestedChannel) ? $requestedChannel : 'all';
$availableChannels = array_filter(CHAT_CHANNELS, static function ($label, $key) use ($pdo, $user) {
    return canAccessChatChannelForUser($pdo, $user, $key);
}, ARRAY_FILTER_USE_BOTH);
$lockMessage = simulationWriteLockMessage($pdo, $user, 'chat');
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);

$messages = chatMessages($pdo, $channel, 0, 0, 30);
if ($messages && empty($_GET['ajax'])) {
    markChatRead($pdo, (int)$user['id'], $channel, (int)end($messages)['id']);
}
$ajaxRequest = !empty($_GET['ajax']);
// One token per rendered composer, so several open tabs can all post.
$chatFormNonce = $ajaxRequest ? '' : issueFormNonce('chat');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Chat</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Chat</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <div class="dispatch-status-bar">
      <div>
        <h2>Dispatch Status</h2>
        <p><?= htmlspecialchars(CHAT_CHANNELS[$channel]) ?> channel · live coordination</p>
      </div>
      <div class="dispatch-stats">
        <span class="status-pill live">LIVE</span>
        <span id="message-count" class="status-pill">Messages: <?= count($messages) ?></span>
      </div>
    </div>
    <p class="auto-refresh">New messages appear automatically while this tab is open.</p>
    <?php if ($flashError): ?><p class="error"><?= htmlspecialchars($flashError) ?></p><?php endif; ?>
    <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php endif; ?>
    <?php if (!$ajaxRequest): ?>
    <nav class="channel-tabs" aria-label="Chat channels">
      <?php foreach ($availableChannels as $channelKey => $channelLabel): ?>
        <a class="<?= $channel === $channelKey ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('public/chat.php?channel=' . urlencode($channelKey))) ?>"><?= htmlspecialchars($channelLabel) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <?php if (!$ajaxRequest): ?>
    <form method="post" action="<?= htmlspecialchars(appUrl('public/post_message.php')) ?>" class="card dispatch-composer" data-submit-once>
      <?= csrfField() ?>
      <input type="hidden" name="message_nonce" value="<?= htmlspecialchars($chatFormNonce) ?>">
      <input type="hidden" name="channel" value="<?= htmlspecialchars($channel) ?>">
      <div class="composer-header">
        <strong>Ops Console</strong>
        <span>Transmit to <?= htmlspecialchars(CHAT_CHANNELS[$channel]) ?></span>
      </div>
      <textarea name="message" rows="2" placeholder="Enter status update, request, or coordination note..." required <?= $lockMessage ? 'disabled' : '' ?>></textarea>
      <button type="submit" <?= $lockMessage ? 'disabled' : '' ?>>Transmit</button>
    </form>
    <?php endif; ?>
    <?php if (count($messages) >= 30): ?>
      <p><button type="button" class="link-button" id="chat-load-older">Load older messages</button></p>
    <?php endif; ?>
    <div id="chat-feed" class="dispatch-feed" role="log" aria-live="polite" aria-label="<?= htmlspecialchars(CHAT_CHANNELS[$channel]) ?> messages" data-live-chat data-chat-channel="<?= htmlspecialchars($channel) ?>" data-chat-scope="<?= htmlspecialchars(chatChangeScope($channel)) ?>" data-chat-count="#message-count" data-chat-older="#chat-load-older">
      <?php foreach ($messages as $message): ?>
        <?php $badge = chatRoleBadge($message['role'] ?? null); ?>
        <article class="dispatch-entry <?= $badge['class'] ?>" data-message-id="<?= (int)$message['id'] ?>">
          <div class="dispatch-meta">
            <span class="dispatch-time"><?= htmlspecialchars($message['created_at']) ?></span>
            <span class="dispatch-role-pill"><?= htmlspecialchars($badge['label']) ?> · <?= htmlspecialchars(CHAT_CHANNELS[$message['channel']] ?? $message['channel']) ?></span>
          </div>
          <div class="dispatch-thread">
            <strong><span class="role-icon" aria-hidden="true"><?= htmlspecialchars($badge['icon']) ?></span><?= htmlspecialchars($message['sender_name']) ?></strong>
            <p><?= htmlspecialchars($message['message']) ?></p>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </main>
</body>
</html>
