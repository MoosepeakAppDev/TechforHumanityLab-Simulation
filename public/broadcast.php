<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);
$message = '';
$messageClass = 'success';

function broadcastRecipients(PDO $pdo, string $audience, string $sector): array {
    if ($audience === 'students') {
        $stmt = $pdo->query("SELECT id FROM users WHERE role = 'student' AND is_suspended = 0");
        return array_map('intval', array_column($stmt->fetchAll(), 'id'));
    }

    if ($audience === 'red_team') {
        $stmt = $pdo->query("SELECT id FROM users WHERE role = 'red_team' AND is_suspended = 0");
        return array_map('intval', array_column($stmt->fetchAll(), 'id'));
    }

    if ($audience === 'sector' && array_key_exists($sector, CHAT_CHANNELS) && !in_array($sector, ['all', 'red_team_ops'], true)) {
        $stmt = $pdo->query("SELECT id, position FROM users WHERE role = 'student' AND is_suspended = 0");
        $recipientIds = [];
        foreach ($stmt->fetchAll() as $recipient) {
            if (positionSectorChannel($pdo, (string)$recipient['position']) === $sector) {
                $recipientIds[] = (int)$recipient['id'];
            }
        }
        return $recipientIds;
    }

    return [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $audience = $_POST['audience'] ?? '';
    $sector = $_POST['sector'] ?? '';
    $subject = trim($_POST['subject'] ?? '');
    $body = trim($_POST['body'] ?? '');
    $createActivity = !empty($_POST['create_activity']);
    $createTimeline = !empty($_POST['create_timeline']);
    $recipients = broadcastRecipients($pdo, $audience, $sector);

    if ($subject === '' || $body === '') {
        $message = 'Please provide both a subject and message.';
        $messageClass = 'error';
    } elseif (!$recipients) {
        $message = 'No recipients matched that broadcast audience.';
        $messageClass = 'error';
    } else {
        $audienceLabel = $audience === 'sector' ? (CHAT_CHANNELS[$sector] ?? $sector) : ($audience === 'red_team' ? 'Red Team' : 'All Students');
        $stmt = $pdo->prepare('INSERT INTO broadcast_messages (sender_id, sender_name, audience, subject, body) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([(int)$user['id'], $user['full_name'], $audienceLabel, $subject, $body]);
        notifyUsers($pdo, $recipients, 'Teacher broadcast: ' . $subject, $body, 'public/notifications.php');

        if ($createActivity) {
            logActivity($pdo, 'teacher_broadcast', 'Teacher broadcast: ' . $subject, $body, $user, 'public/broadcast.php');
        }
        if ($createTimeline) {
            addTimelineEvent($pdo, 'Teacher broadcast: ' . $subject, $body);
            logActivity($pdo, 'timeline_event', 'Timeline event added: Teacher broadcast: ' . $subject, $body, $user, 'public/timeline.php');
        }

        $message = 'Broadcast sent to ' . count($recipients) . ' recipient' . (count($recipients) === 1 ? '' : 's') . '.';
    }
}

$recentStmt = $pdo->query('SELECT * FROM broadcast_messages ORDER BY created_at DESC LIMIT 20');
$recentBroadcasts = $recentStmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Teacher Broadcast</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Teacher Broadcast</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="dashboard-grid">
      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Send Broadcast</h2>
        </div>
        <form method="post">
          <?= csrfField() ?>
          <label>Audience</label>
          <select name="audience" id="broadcast-audience">
            <option value="students">All Students</option>
            <option value="red_team">Red Team</option>
            <option value="sector">One Sector</option>
          </select>
          <label id="broadcast-sector-label">Sector</label>
          <select name="sector" id="broadcast-sector">
            <?php foreach (CHAT_CHANNELS as $channelKey => $channelLabel): ?>
              <?php if (!in_array($channelKey, ['all', 'red_team_ops'], true)): ?>
                <option value="<?= htmlspecialchars($channelKey) ?>"><?= htmlspecialchars($channelLabel) ?></option>
              <?php endif; ?>
            <?php endforeach; ?>
          </select>
          <label>Subject</label>
          <input type="text" name="subject" required>
          <label>Message</label>
          <textarea name="body" rows="6" required></textarea>
          <label class="checkbox-row">
            <input type="checkbox" name="create_activity" value="1" checked>
            Create activity feed entry
          </label>
          <label class="checkbox-row">
            <input type="checkbox" name="create_timeline" value="1">
            Create timeline entry
          </label>
          <button type="submit">Send Broadcast</button>
        </form>
      </article>
      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2>Recent Broadcasts</h2>
        </div>
        <div class="feed-list scroll-feed">
          <?php if (!$recentBroadcasts): ?><p class="empty-state">No broadcasts have been sent yet.</p><?php endif; ?>
          <?php foreach ($recentBroadcasts as $broadcast): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars($broadcast['subject']) ?></strong>
              <p><?= htmlspecialchars($broadcast['body']) ?></p>
              <small><?= htmlspecialchars($broadcast['audience']) ?> · <?= htmlspecialchars($broadcast['created_at']) ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
  <script>
    const audience = document.getElementById('broadcast-audience');
    const sector = document.getElementById('broadcast-sector');
    const sectorLabel = document.getElementById('broadcast-sector-label');
    const syncSector = () => {
      const show = audience && audience.value === 'sector';
      if (sector) {
        sector.style.display = show ? '' : 'none';
        sector.disabled = !show;
      }
      if (sectorLabel) {
        sectorLabel.style.display = show ? '' : 'none';
      }
    };
    if (audience) {
      audience.addEventListener('change', syncSector);
      syncSector();
    }
  </script>
</body>
</html>
