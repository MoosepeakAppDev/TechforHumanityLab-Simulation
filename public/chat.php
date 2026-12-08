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
    <div id="chat-feed" class="dispatch-feed" role="log" aria-live="polite" aria-label="<?= htmlspecialchars(CHAT_CHANNELS[$channel]) ?> messages">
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
  <script>
    (() => {
      // Incremental chat: fetch only messages newer than the last one shown,
      // append them, and poll only while this tab is visible. The old version
      // re-downloaded and re-rendered the whole page every 5 seconds in every tab.
      const chatFeed = document.getElementById('chat-feed');
      const messageCount = document.getElementById('message-count');
      const channel = <?= json_encode($channel) ?>;
      const MAX_MESSAGES = 200;
      document.body.dataset.chatChannel = channel; // no toasts for the channel being read
      const POLL_MS = 8000;
      const ids = () => Array.from(chatFeed.querySelectorAll('[data-message-id]')).map(node => Number(node.dataset.messageId));
      let lastId = Math.max(0, ...ids());
      const build = (item, isNew) => {
        const entry = document.createElement('article');
        entry.className = 'dispatch-entry ' + item.role_class + (isNew ? ' new-message' : '');
        entry.dataset.messageId = item.id;
        const meta = document.createElement('div');
        meta.className = 'dispatch-meta';
        const time = document.createElement('span');
        time.className = 'dispatch-time';
        time.textContent = item.created_at;
        const pill = document.createElement('span');
        pill.className = 'dispatch-role-pill';
        pill.textContent = item.role_label + ' · ' + item.channel_label;
        meta.append(time, pill);
        const thread = document.createElement('div');
        thread.className = 'dispatch-thread';
        const name = document.createElement('strong');
        const icon = document.createElement('span');
        icon.className = 'role-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = item.role_icon;
        name.append(icon, document.createTextNode(item.sender));
        const body = document.createElement('p');
        body.textContent = item.message;
        thread.append(name, body);
        entry.append(meta, thread);
        return entry;
      };
      const updateCount = () => {
        if (messageCount) {
          messageCount.textContent = 'Messages: ' + chatFeed.querySelectorAll('.dispatch-entry').length;
        }
      };
      let polling = false;
      const poll = async () => {
        if (polling || document.visibilityState !== 'visible' || !window.SimApp || !SimApp.api) {
          return;
        }
        polling = true;
        try {
          const data = await SimApp.api('GET', 'public/api/chat.php', { channel, after_id: lastId, mark_read: 1 });
          if (data.messages && data.messages.length) {
            const nearBottom = window.innerHeight + window.scrollY >= document.body.scrollHeight - 120;
            const fragment = document.createDocumentFragment();
            data.messages.forEach(item => {
              if (item.id > lastId) {
                fragment.append(build(item, true));
                lastId = item.id;
              }
            });
            chatFeed.append(fragment);
            while (chatFeed.children.length > MAX_MESSAGES) {
              chatFeed.firstElementChild.remove();
            }
            updateCount();
            if (nearBottom) {
              chatFeed.lastElementChild.scrollIntoView({ block: 'end' });
            }
          }
        } catch (error) {
          // Signed-out and network states are surfaced by SimApp.
        } finally {
          polling = false;
        }
      };
      setInterval(poll, POLL_MS);
      document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { poll(); } });

      const older = document.getElementById('chat-load-older');
      if (older) {
        older.addEventListener('click', async () => {
          const firstId = Math.min(...ids());
          older.disabled = true;
          try {
            const data = await SimApp.api('GET', 'public/api/chat.php', { channel, before_id: firstId });
            const fragment = document.createDocumentFragment();
            data.messages.forEach(item => fragment.append(build(item, false)));
            chatFeed.prepend(fragment);
            updateCount();
            if (!data.has_more) {
              older.parentElement.remove();
            }
          } finally {
            older.disabled = false;
          }
        });
      }
      updateCount();
    })();
  </script>
</body>
</html>
