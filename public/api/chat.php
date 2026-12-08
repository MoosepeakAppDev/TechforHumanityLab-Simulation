<?php
// GET ?channel=C&after_id=N   -> messages newer than N (polling; usually empty)
// GET ?channel=C&before_id=N  -> the previous page of older messages
require __DIR__ . '/../../includes/api.php';

[$pdo, $user] = apiBootstrap();
apiReleaseSession();
$channel = (string)($_GET['channel'] ?? 'all');
if (!array_key_exists($channel, CHAT_CHANNELS) || !canAccessChatChannelForUser($pdo, $user, $channel)) {
    apiJson(['error' => 'forbidden'], 403);
}
$afterId = max(0, (int)($_GET['after_id'] ?? 0));
$beforeId = max(0, (int)($_GET['before_id'] ?? 0));
$rows = chatMessages($pdo, $channel, $afterId, $beforeId, $beforeId > 0 ? 30 : 50);
if (!empty($_GET['mark_read']) && $beforeId === 0) {
    // The tab is open on this channel, so these posts have been seen.
    markChatRead($pdo, (int)$user['id'], $channel, $rows ? (int)end($rows)['id'] : $afterId);
}
apiJson(['messages' => array_map('chatMessageForJson', $rows), 'has_more' => $beforeId > 0 && count($rows) === 30]);
