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
$settingsMessage = '';

// Opening a notification marks it read and goes to the related page.
if (isset($_GET['open'])) {
    $openStmt = $pdo->prepare('SELECT related_url FROM notifications WHERE id = ? AND user_id = ? LIMIT 1');
    $openStmt->execute([(int)$_GET['open'], (int)$user['id']]);
    $target = $openStmt->fetchColumn();
    if ($target !== false) {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')->execute([(int)$_GET['open'], (int)$user['id']]);
        bumpUserChanges([(int)$user['id']]);
        $relatedUrl = safeRelatedUrl((string)$target);
        header('Location: ' . appUrl($relatedUrl ?? 'public/notifications.php'));
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'mark_one') {
        $notificationId = (int)($_POST['notification_id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?');
        $stmt->execute([$notificationId, $user['id']]);
        bumpUserChanges([(int)$user['id']]);
    } elseif ($action === 'mark_all') {
        $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?');
        $stmt->execute([$user['id']]);
        bumpUserChanges([(int)$user['id']]);
    } elseif ($action === 'mute') {
        setUserMutedTypes($pdo, (int)$user['id'], (array)($_POST['muted_types'] ?? []));
        bumpUserChanges([(int)$user['id']]);
        $settingsMessage = 'Notification settings saved.';
    }
}

$totalStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ?');
$totalStmt->execute([$user['id']]);
[$notificationPage, $notificationPageCount, $notificationOffset] = paginate((int)$totalStmt->fetchColumn(), 25, $_GET['page'] ?? 1);
$stmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY is_read ASC, created_at DESC, id DESC LIMIT 25 OFFSET ' . (int)$notificationOffset);
$stmt->execute([$user['id']]);
$notifications = $stmt->fetchAll();

$stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$stmt->execute([$user['id']]);
$unreadCount = (int)$stmt->fetchColumn();
$mutedTypes = userMutedTypes($pdo, (int)$user['id']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Notifications</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Notifications</h1>
      <p><?= $unreadCount ?> unread</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($notifications): ?>
      <form method="post" class="inline-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="mark_all">
        <button type="submit">Mark All Read</button>
      </form>
    <?php endif; ?>

    <?php if ($settingsMessage): ?><p class="success" role="status"><?= htmlspecialchars($settingsMessage) ?></p><?php endif; ?>
    <details class="card notification-settings" <?= $settingsMessage ? 'open' : '' ?>>
      <summary>Mute settings</summary>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="mute">
        <fieldset>
          <legend>Turn off pop-ups and badge counts for:</legend>
          <?php foreach (notificationTypes() as $type => $label): ?>
            <label class="checkbox-row">
              <input type="checkbox" name="muted_types[]" value="<?= htmlspecialchars($type) ?>" <?= in_array($type, $mutedTypes, true) ? 'checked' : '' ?>>
              <span><?= htmlspecialchars($label) ?></span>
            </label>
          <?php endforeach; ?>
        </fieldset>
        <p class="form-note">Muted notifications are still listed here. Unread direct messages always show a badge on Messages, even when muted.</p>
        <button type="submit">Save settings</button>
      </form>
    </details>

    <section class="notification-list">
      <?php if (!$notifications): ?><p class="empty-state">No notifications yet.</p><?php endif; ?>
      <?php foreach ($notifications as $notification): ?>
        <article class="notification-item <?= (int)$notification['is_read'] === 0 ? 'unread' : '' ?>">
          <div>
            <span class="notification-type"><?= htmlspecialchars(notificationTypeLabel((string)($notification['type'] ?? 'general'))) ?></span>
            <strong><?= htmlspecialchars($notification['title']) ?></strong>
            <?php if (!empty($notification['body'])): ?><p><?= htmlspecialchars($notification['body']) ?></p><?php endif; ?>
            <small><?= htmlspecialchars($notification['created_at']) ?></small>
            <?php $relatedUrl = safeRelatedUrl($notification['related_url'] ?? null); ?>
            <?php if ($relatedUrl): ?>
              <a href="<?= htmlspecialchars(appUrl('public/notifications.php?open=' . (int)$notification['id'])) ?>">Open related page</a>
            <?php endif; ?>
          </div>
          <?php if ((int)$notification['is_read'] === 0): ?>
            <form method="post">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="mark_one">
              <input type="hidden" name="notification_id" value="<?= (int)$notification['id'] ?>">
              <button type="submit">Mark Read</button>
            </form>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </section>
    <?= pagerHtml('public/notifications.php', $notificationPage, $notificationPageCount, 'Notification pages') ?>
  </main>
</body>
</html>
