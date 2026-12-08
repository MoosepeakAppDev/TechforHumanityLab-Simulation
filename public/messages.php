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
$message = '';
$messageClass = 'success';
$lockMessage = simulationWriteLockMessage($pdo, $user, 'private_message');
if (empty($_SESSION['private_message_form_nonce'])) {
    $_SESSION['private_message_form_nonce'] = bin2hex(random_bytes(16));
}
$privateMessageFormNonce = $_SESSION['private_message_form_nonce'];

function privateMessageRecipients(PDO $pdo, array $user, string $recipientType, int $recipientUserId): array {
    $currentUserId = (int)$user['id'];

  if ($recipientType === 'individual') {
    $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_suspended = 0 AND id <> ? LIMIT 1');
    $stmt->execute([$recipientUserId, $currentUserId]);
    $recipientId = (int)$stmt->fetchColumn();
    return $recipientId > 0 ? [['id' => $recipientId, 'group' => null]] : [];
  }

    if ($recipientType === 'student') {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'student' AND is_suspended = 0 AND id <> ? LIMIT 1");
        $stmt->execute([$recipientUserId, $currentUserId]);
        $recipientId = (int)$stmt->fetchColumn();
        return $recipientId > 0 ? [['id' => $recipientId, 'group' => null]] : [];
    }

    if ($recipientType === 'teacher') {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE role = 'admin' AND is_suspended = 0 AND id <> ? ORDER BY full_name");
        $stmt->execute([$currentUserId]);
        return array_map(static function ($row) {
            return ['id' => (int)$row['id'], 'group' => 'teacher'];
        }, $stmt->fetchAll());
    }

    if ($recipientType === 'red_team') {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE role = 'red_team' AND is_suspended = 0 AND id <> ? ORDER BY full_name");
        $stmt->execute([$currentUserId]);
        return array_map(static function ($row) {
            return ['id' => (int)$row['id'], 'group' => 'red_team'];
        }, $stmt->fetchAll());
    }

    return [];
}

function privateMessageRecipientLabel(?string $group, ?string $recipientName = null): string {
    if ($group === 'teacher') {
        return 'Teacher / Admin';
    }
    if ($group === 'red_team') {
        return 'Red Team';
    }

    return $recipientName ?: 'Individual';
}

function collapsePrivateMessageCopies(array $messages, int $viewerId): array {
    $collapsed = [];

    foreach ($messages as $item) {
        $item['recipient_count'] = $item['recipient_count'] ?? 1;
        if ((int)$item['sender_id'] !== $viewerId) {
            $collapsed[] = $item;
            continue;
        }

        $key = implode('|', [
            (string)($item['thread_id'] ?: $item['id']),
            (string)($item['parent_id'] ?? ''),
            (string)$item['sender_id'],
            (string)($item['recipient_group'] ?? ''),
            (string)$item['subject'],
            (string)$item['body'],
            (string)$item['created_at'],
        ]);

        if (!isset($collapsed[$key])) {
            $collapsed[$key] = $item;
            continue;
        }

        $collapsed[$key]['recipient_count'] = (int)$collapsed[$key]['recipient_count'] + 1;
    }

    return array_values($collapsed);
}

function accessibleThreadMessages(PDO $pdo, int $threadId, int $userId): array {
    if ($threadId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare('SELECT pm.*, sender.full_name AS sender_name, sender.role AS sender_role, recipient.full_name AS recipient_name, recipient.role AS recipient_role FROM private_messages pm JOIN users sender ON sender.id = pm.sender_id JOIN users recipient ON recipient.id = pm.recipient_id WHERE COALESCE(pm.thread_id, pm.id) = ? AND (pm.sender_id = ? OR pm.recipient_id = ?) ORDER BY pm.created_at ASC, pm.id ASC');
    $stmt->execute([$threadId, $userId, $userId]);
    return $stmt->fetchAll();
}

function threadReplyRecipients(PDO $pdo, array $threadMessages, int $userId): array {
    $ids = [];
    foreach ($threadMessages as $message) {
        foreach (['sender_id', 'recipient_id'] as $key) {
            $id = (int)$message[$key];
            if ($id > 0 && $id !== $userId) {
                $ids[$id] = $id;
            }
        }
    }

    if (!$ids) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id FROM users WHERE is_suspended = 0 AND id IN ($placeholders)");
    $stmt->execute(array_values($ids));
    return array_map('intval', array_column($stmt->fetchAll(), 'id'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? '';
    $requiresMessageNonce = in_array($action, ['send', 'reply'], true);
    $postedMessageNonce = (string)($_POST['message_nonce'] ?? '');
    $messageNonceValid = !$requiresMessageNonce || ($privateMessageFormNonce !== '' && hash_equals($privateMessageFormNonce, $postedMessageNonce));

    if ($requiresMessageNonce && !$messageNonceValid) {
        $message = 'That message was already submitted. Please reload the page before sending it again.';
        $messageClass = 'error';
    } elseif ($action === 'send') {
        $recipientType = $_POST['recipient_type'] ?? '';
        $recipientUserId = (int)($_POST['recipient_user_id'] ?? 0);
        $subject = trim($_POST['subject'] ?? '');
        $body = trim($_POST['body'] ?? '');
        $recipients = privateMessageRecipients($pdo, $user, $recipientType, $recipientUserId);

        if ($lockMessage !== null) {
            $message = $lockMessage;
            $messageClass = 'error';
        } elseif ($subject === '' || $body === '') {
            $message = 'Please provide both a subject and message.';
            $messageClass = 'error';
        } elseif (!$recipients) {
            $message = 'No valid recipients were found for that selection.';
            $messageClass = 'error';
        } else {
            $stmt = $pdo->prepare('INSERT INTO private_messages (sender_id, recipient_id, recipient_group, subject, body, thread_id, parent_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $threadStmt = $pdo->prepare('UPDATE private_messages SET thread_id = ? WHERE id = ?');
            $threadId = null;
            foreach ($recipients as $recipient) {
                $stmt->execute([(int)$user['id'], (int)$recipient['id'], $recipient['group'], $subject, $body, $threadId, null]);
                $lastMessageId = (int)$pdo->lastInsertId();
                if ($threadId === null) {
                    $threadId = $lastMessageId;
                    $threadStmt->execute([$threadId, $lastMessageId]);
                }
                notifyUser($pdo, (int)$recipient['id'], 'New private message', $subject . ' from ' . $user['full_name'], 'public/messages.php?thread_id=' . $threadId);
            }

            awardPoint($pdo, $user, 'private_message_sent', $lastMessageId ?? null);
            logActivity($pdo, 'private_message_sent', 'Private message sent: ' . $subject, null, $user, 'public/messages.php');
            $message = 'Private message sent to ' . count($recipients) . ' recipient' . (count($recipients) === 1 ? '' : 's') . '.';
            $_SESSION['private_message_form_nonce'] = bin2hex(random_bytes(16));
            $privateMessageFormNonce = $_SESSION['private_message_form_nonce'];
        }
    } elseif ($action === 'reply') {
        $threadId = (int)($_POST['thread_id'] ?? 0);
        $body = trim($_POST['body'] ?? '');
        $threadMessages = accessibleThreadMessages($pdo, $threadId, (int)$user['id']);
        $recipients = threadReplyRecipients($pdo, $threadMessages, (int)$user['id']);
        $root = $threadMessages[0] ?? null;
        $subject = (string)($root['subject'] ?? 'Private message');
        $parentId = (int)($threadMessages[count($threadMessages) - 1]['id'] ?? $threadId);

        if ($lockMessage !== null) {
            $message = $lockMessage;
            $messageClass = 'error';
        } elseif ($body === '') {
            $message = 'Please enter a reply.';
            $messageClass = 'error';
        } elseif (!$threadMessages || !$recipients) {
            $message = 'That thread is not available for replies.';
            $messageClass = 'error';
        } else {
            $stmt = $pdo->prepare('INSERT INTO private_messages (sender_id, recipient_id, recipient_group, subject, body, thread_id, parent_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($recipients as $recipientId) {
                $stmt->execute([(int)$user['id'], (int)$recipientId, null, $subject, $body, $threadId, $parentId]);
                $lastMessageId = (int)$pdo->lastInsertId();
                notifyUser($pdo, (int)$recipientId, 'New private message reply', $subject . ' from ' . $user['full_name'], 'public/messages.php?thread_id=' . $threadId);
            }
            awardPoint($pdo, $user, 'private_message_sent', $lastMessageId ?? null);
            logActivity($pdo, 'private_message_sent', 'Private message reply: ' . $subject, null, $user, 'public/messages.php?thread_id=' . $threadId);
            $message = 'Reply sent.';
            $_SESSION['private_message_form_nonce'] = bin2hex(random_bytes(16));
            $privateMessageFormNonce = $_SESSION['private_message_form_nonce'];
        }
    } elseif ($action === 'mark_read') {
        $messageId = (int)($_POST['message_id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE private_messages SET is_read = 1 WHERE id = ? AND recipient_id = ?');
        $stmt->execute([$messageId, (int)$user['id']]);
    } elseif ($action === 'mark_all') {
        $stmt = $pdo->prepare('UPDATE private_messages SET is_read = 1 WHERE recipient_id = ?');
        $stmt->execute([(int)$user['id']]);
    }
}

$studentStmt = $pdo->prepare('SELECT id, full_name, role, position FROM users WHERE is_suspended = 0 AND id <> ? ORDER BY full_name');
$studentStmt->execute([(int)$user['id']]);
$students = $studentStmt->fetchAll();
$selectedRecipientType = in_array(($_GET['recipient_type'] ?? ''), ['individual', 'student', 'teacher', 'red_team'], true) ? (string)$_GET['recipient_type'] : 'student';
$selectedRecipientId = (int)($_GET['recipient_id'] ?? 0);

$inboxStmt = $pdo->prepare('SELECT pm.*, sender.full_name AS sender_name, sender.role AS sender_role FROM private_messages pm JOIN users sender ON sender.id = pm.sender_id WHERE pm.recipient_id = ? ORDER BY pm.is_read ASC, pm.created_at DESC LIMIT 100');
$inboxStmt->execute([(int)$user['id']]);
$inboxMessages = $inboxStmt->fetchAll();

$sentStmt = $pdo->prepare("
    SELECT pm.*, recipient.full_name AS recipient_name, recipient.role AS recipient_role, grouped.recipient_count
    FROM private_messages pm
    JOIN (
        SELECT
            MIN(id) AS representative_id,
            COUNT(*) AS recipient_count,
            MAX(created_at) AS latest_created_at
        FROM private_messages
        WHERE sender_id = ?
        GROUP BY
            CASE
                WHEN recipient_group IS NOT NULL AND recipient_group <> '' THEN CONCAT('group:', recipient_group, ':', subject, ':', body, ':', DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s'))
                WHEN thread_id IS NOT NULL THEN CONCAT('thread:', thread_id)
                ELSE CONCAT('message:', id)
            END
    ) grouped ON grouped.representative_id = pm.id
    JOIN users recipient ON recipient.id = pm.recipient_id
    ORDER BY grouped.latest_created_at DESC
    LIMIT 100
");
$sentStmt->execute([(int)$user['id']]);
$sentMessages = $sentStmt->fetchAll();

$activeThreadId = (int)($_GET['thread_id'] ?? $_POST['thread_id'] ?? 0);
$threadMessages = accessibleThreadMessages($pdo, $activeThreadId, (int)$user['id']);
$displayThreadMessages = collapsePrivateMessageCopies($threadMessages, (int)$user['id']);
if ($threadMessages) {
    $markThreadReadStmt = $pdo->prepare('UPDATE private_messages SET is_read = 1 WHERE COALESCE(thread_id, id) = ? AND recipient_id = ?');
    $markThreadReadStmt->execute([$activeThreadId, (int)$user['id']]);
}

$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM private_messages WHERE recipient_id = ? AND is_read = 0');
$unreadStmt->execute([(int)$user['id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Private Messages</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Private Messages</h1>
      <p><?= $unreadCount ?> unread</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php endif; ?>
    <?php if ($message && $message !== $lockMessage): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>

    <?php if ($threadMessages): ?>
      <section class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2><?= htmlspecialchars($threadMessages[0]['subject']) ?></h2>
          <a href="<?= htmlspecialchars(appUrl('public/messages.php')) ?>">Back to inbox</a>
        </div>
        <div class="message-thread">
          <?php foreach ($displayThreadMessages as $threadItem): ?>
            <article class="feed-item message-item <?= (int)$threadItem['sender_id'] === (int)$user['id'] ? 'sent' : 'unread' ?>">
              <strong><?= htmlspecialchars($threadItem['sender_name']) ?></strong>
              <small>To <?= htmlspecialchars(privateMessageRecipientLabel($threadItem['recipient_group'], $threadItem['recipient_name'])) ?><?= (int)($threadItem['recipient_count'] ?? 1) > 1 ? ' · ' . (int)$threadItem['recipient_count'] . ' recipients' : '' ?> · <?= htmlspecialchars($threadItem['created_at']) ?></small>
              <p><?= nl2br(htmlspecialchars($threadItem['body'])) ?></p>
            </article>
          <?php endforeach; ?>
        </div>
        <form method="post" class="card">
          <?= csrfField() ?>
          <input type="hidden" name="message_nonce" value="<?= htmlspecialchars($privateMessageFormNonce) ?>">
          <input type="hidden" name="action" value="reply">
          <input type="hidden" name="thread_id" value="<?= (int)$activeThreadId ?>">
          <label>Reply</label>
          <textarea name="body" rows="4" required <?= $lockMessage ? 'disabled' : '' ?>></textarea>
          <button type="submit" <?= $lockMessage ? 'disabled' : '' ?>>Send Reply</button>
        </form>
      </section>
    <?php endif; ?>

    <section class="dashboard-grid">
      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Send Message</h2>
        </div>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="message_nonce" value="<?= htmlspecialchars($privateMessageFormNonce) ?>">
          <input type="hidden" name="action" value="send">
          <label>Recipient</label>
          <select name="recipient_type" id="recipient-type" required>
            <option value="individual" <?= $selectedRecipientType === 'individual' ? 'selected' : '' ?>>Individual</option>
            <option value="student">Student</option>
            <option value="teacher">Teacher / Admin</option>
            <option value="red_team">Red Team</option>
          </select>
          <label id="student-recipient-label">Student recipient</label>
          <select name="recipient_user_id" id="student-recipient">
            <?php foreach ($students as $student): ?>
              <option value="<?= (int)$student['id'] ?>" <?= $selectedRecipientId === (int)$student['id'] ? 'selected' : '' ?>><?= htmlspecialchars($student['full_name']) ?><?= !empty($student['position']) ? ' · ' . htmlspecialchars($student['position']) : '' ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (!$students): ?><p class="form-note">No other student accounts are available for direct messages yet.</p><?php endif; ?>
          <label>Subject</label>
          <input type="text" name="subject" required>
          <label>Message</label>
          <textarea name="body" rows="6" required></textarea>
          <button type="submit" <?= $lockMessage ? 'disabled' : '' ?>>Send Private Message</button>
        </form>
      </article>

      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2>Inbox</h2>
          <?php if ($inboxMessages): ?>
            <form method="post" class="inline-heading-form">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="mark_all">
              <button type="submit">Mark All Read</button>
            </form>
          <?php endif; ?>
        </div>
        <div class="feed-list scroll-feed message-feed">
          <?php if (!$inboxMessages): ?><p class="empty-state">No private messages yet.</p><?php endif; ?>
          <?php foreach ($inboxMessages as $item): ?>
            <article class="feed-item message-item <?= (int)$item['is_read'] === 0 ? 'unread' : '' ?>">
              <strong><?= htmlspecialchars($item['subject']) ?></strong>
              <small>From <?= htmlspecialchars($item['sender_name']) ?> · <?= htmlspecialchars($item['created_at']) ?></small>
              <?php if (!empty($item['recipient_group'])): ?><small>To <?= htmlspecialchars(privateMessageRecipientLabel($item['recipient_group'])) ?></small><?php endif; ?>
              <p><?= nl2br(htmlspecialchars($item['body'])) ?></p>
              <p><a href="<?= htmlspecialchars(appUrl('public/messages.php?thread_id=' . (int)($item['thread_id'] ?: $item['id']))) ?>">Open Thread</a></p>
              <?php if ((int)$item['is_read'] === 0): ?>
                <form method="post" class="inline-form compact-inline-form">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="mark_read">
                  <input type="hidden" name="message_id" value="<?= (int)$item['id'] ?>">
                  <button type="submit">Mark Read</button>
                </form>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      </article>

      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Sent Messages</h2>
        </div>
        <div class="feed-list scroll-feed message-feed">
          <?php if (!$sentMessages): ?><p class="empty-state">No sent private messages yet.</p><?php endif; ?>
          <?php foreach ($sentMessages as $item): ?>
            <article class="feed-item message-item">
              <strong><?= htmlspecialchars($item['subject']) ?></strong>
              <small>To <?= htmlspecialchars(privateMessageRecipientLabel($item['recipient_group'], $item['recipient_name'])) ?><?= (int)($item['recipient_count'] ?? 1) > 1 ? ' · ' . (int)$item['recipient_count'] . ' recipients' : '' ?> · <?= htmlspecialchars($item['created_at']) ?></small>
              <p><?= nl2br(htmlspecialchars($item['body'])) ?></p>
              <p><a href="<?= htmlspecialchars(appUrl('public/messages.php?thread_id=' . (int)($item['thread_id'] ?: $item['id']))) ?>">Open Thread</a></p>
            </article>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
  <script>
    const recipientType = document.getElementById('recipient-type');
    const studentRecipient = document.getElementById('student-recipient');
    const studentRecipientLabel = document.getElementById('student-recipient-label');
    const syncRecipientVisibility = () => {
      const showStudent = recipientType && ['student', 'individual'].includes(recipientType.value);
      if (studentRecipient) {
        studentRecipient.style.display = showStudent ? '' : 'none';
        studentRecipient.disabled = !showStudent;
      }
      if (studentRecipientLabel) {
        studentRecipientLabel.textContent = recipientType.value === 'individual' ? 'Individual recipient' : 'Student recipient';
        studentRecipientLabel.style.display = showStudent ? '' : 'none';
      }
    };
    if (recipientType) {
      recipientType.addEventListener('change', syncRecipientVisibility);
      syncRecipientVisibility();
    }
    document.querySelectorAll('form').forEach(form => {
      form.addEventListener('submit', () => {
        const submitter = form.querySelector('button[type="submit"]');
        if (submitter && !submitter.disabled) {
          submitter.disabled = true;
          submitter.dataset.originalText = submitter.textContent;
          submitter.textContent = 'Sending...';
        }
      });
    });
  </script>
</body>
</html>
