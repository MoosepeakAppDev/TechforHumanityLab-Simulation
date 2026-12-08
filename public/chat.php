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
if (empty($_SESSION['chat_form_nonce'])) {
    $_SESSION['chat_form_nonce'] = bin2hex(random_bytes(16));
}
$chatFormNonce = $_SESSION['chat_form_nonce'];

$stmt = $pdo->prepare('SELECT cm.id, cm.sender_name, cm.message, cm.channel, cm.created_at, COALESCE(u.role, (SELECT legacy_user.role FROM users legacy_user WHERE legacy_user.full_name = cm.sender_name ORDER BY legacy_user.id ASC LIMIT 1)) AS role FROM chat_messages cm LEFT JOIN users u ON u.id = cm.user_id WHERE cm.channel = ? ORDER BY cm.created_at DESC LIMIT 20');
$stmt->execute([$channel]);
$messages = $stmt->fetchAll();
$ajaxRequest = !empty($_GET['ajax']);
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
    <p class="auto-refresh">Auto-refreshing every 5 seconds</p>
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
    <form method="post" action="<?= htmlspecialchars(appUrl('public/post_message.php')) ?>" class="card dispatch-composer">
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
    <div id="chat-feed" class="dispatch-feed">
      <?php $messageCount = count($messages); foreach (array_reverse($messages) as $index => $message): ?>
        <?php
          $role = $message['role'] ?? 'student';
          $roleClass = 'dispatch-role-neutral';
          $roleLabel = 'Field Unit';
          $roleIcon = '◌';
          if ($role === 'admin') {
            $roleClass = 'dispatch-role-admin';
            $roleLabel = 'Command';
            $roleIcon = '⌘';
          } elseif ($role === 'red_team') {
            $roleClass = 'dispatch-role-red';
            $roleLabel = 'Red Team';
            $roleIcon = '⚠';
          } else {
            $roleClass = 'dispatch-role-student';
            $roleLabel = 'Field Unit';
            $roleIcon = '◉';
          }
          $newMessageClass = ($index === $messageCount - 1) ? 'new-message' : '';
        ?>
        <article class="dispatch-entry <?= $roleClass ?> <?= $newMessageClass ?>">
          <div class="dispatch-meta">
            <span class="dispatch-time"><?= htmlspecialchars($message['created_at']) ?></span>
            <span class="dispatch-role-pill"><?= htmlspecialchars($roleLabel) ?> · <?= htmlspecialchars(CHAT_CHANNELS[$message['channel']] ?? $message['channel']) ?></span>
          </div>
          <div class="dispatch-thread">
            <strong><span class="role-icon" aria-hidden="true"><?= htmlspecialchars($roleIcon) ?></span><?= htmlspecialchars($message['sender_name']) ?></strong>
            <p><?= htmlspecialchars($message['message']) ?></p>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </main>
  <script>
    const chatFeed = document.getElementById('chat-feed');
    const messageCount = document.getElementById('message-count');
    const chatRefreshUrl = <?= json_encode(appUrl('public/chat.php?ajax=1&channel=' . urlencode($channel)), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const updateMessageCount = () => {
      if (messageCount && chatFeed) {
        const count = chatFeed.querySelectorAll('.dispatch-entry').length;
        messageCount.textContent = `Messages: ${count}`;
      }
    };
    const refreshChat = () => {
      fetch(chatRefreshUrl)
        .then(response => response.text())
        .then(html => {
          const parser = new DOMParser();
          const doc = parser.parseFromString(html, 'text/html');
          const nextFeed = doc.getElementById('chat-feed');
          if (nextFeed && chatFeed) {
            chatFeed.innerHTML = nextFeed.innerHTML;
            const newestEntry = chatFeed.querySelector('.dispatch-entry:last-of-type');
            if (newestEntry) {
              newestEntry.classList.add('new-message');
            }
            updateMessageCount();
          }
        })
        .catch(() => {});
    };
    updateMessageCount();
    setInterval(refreshChat, 5000);
    document.querySelectorAll('form').forEach(form => {
      form.addEventListener('submit', (event) => {
        if (form.dataset.submitting === 'true') {
          event.preventDefault();
          return;
        }
        form.dataset.submitting = 'true';
        const submitter = form.querySelector('button[type="submit"]');
        if (submitter && !submitter.disabled) {
          submitter.disabled = true;
          submitter.textContent = 'Transmitting...';
        }
      });
    });
  </script>
</body>
</html>
