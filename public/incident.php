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
$currentDay = getCurrentSimulationDay($pdo);
$isStaff = in_array($user['role'] ?? '', ['admin', 'red_team'], true);
$injectId = (int)($_GET['id'] ?? 0);
$inject = releasedInject($pdo, $injectId, $isStaff && ($user['role'] ?? '') === 'admin' ? 5 : $currentDay, $isStaff);

if (!$inject) {
    http_response_code(404);
} else {
    watchIncidentThread($injectId);
    $pdo->prepare('INSERT INTO incident_reads (user_id, inject_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE read_at = CURRENT_TIMESTAMP')->execute([(int)$user['id'], $injectId]);
    $required = injectRequiredPositions($inject);
    $myPositions = userPositionNames($pdo, $user);
    $holdersByPosition = [];
    if ($required) {
        $directory = array_column(personnelDirectory($pdo), null, 'position');
        foreach ($required as $position) {
            $holdersByPosition[$position] = $directory[$position]['occupants'] ?? [];
        }
    }

    // Reports filed for this incident that this user may see.
    $sql = "SELECT r.id, r.title, r.status, r.submitted_by_name, r.submitter_position, r.created_at FROM reports r JOIN report_inject_links ril ON ril.report_id = r.id WHERE ril.inject_id = ?";
    $params = [$injectId];
    if (!$isStaff) {
        [$participantSql, $participantParams] = reportParticipantCondition($pdo, $user, 'r');
        $sql .= " AND (r.status IN ('accepted', 'finalized') OR $participantSql)";
        $params = array_merge($params, $participantParams);
    } else {
        $sql .= " AND r.status <> 'draft'";
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY r.created_at ASC');
    $stmt->execute($params);
    $incidentReports = $stmt->fetchAll();
    $threadMessages = chatMessages($pdo, 'incident', 0, 0, 30, $injectId);
    $threadLock = simulationWriteLockMessage($pdo, $user, 'chat');
    $threadNonce = issueFormNonce('chat');
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($inject['title'] ?? 'Incident') ?></title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Incident</h1><p>Summary, required roles and reports</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if (!$inject): ?>
      <article class="card">
        <h2>Incident not available</h2>
        <p>This incident has not been released yet, has been cleared, or does not exist.</p>
        <p><a href="<?= htmlspecialchars(appUrl('public/my_incidents.php')) ?>">Back to My Incidents</a></p>
      </article>
    <?php else: ?>
      <article class="card incident-detail">
        <h2><?= htmlspecialchars($inject['title']) ?></h2>
        <p class="form-note">Day <?= (int)$inject['release_day'] ?><?= trim((string)$inject['location']) !== '' ? ' · ' . htmlspecialchars($inject['location']) : '' ?><?= !empty($inject['is_cleared']) ? ' · Cleared' : '' ?></p>
        <p><?= nl2br(htmlspecialchars($inject['description'])) ?></p>
        <?= injectSupportLinksHtml($inject) ?>
        <?php if (!empty($inject['image_path'])): ?>
          <img class="inject-image" src="<?= htmlspecialchars(appResourceUrl($inject['image_path'])) ?>" alt="<?= htmlspecialchars($inject['title']) ?>" loading="lazy">
        <?php endif; ?>
        <div class="inline-actions">
          <?php if (canSubmitIncidentReports($pdo, $user)): ?>
            <a class="button-link" href="<?= htmlspecialchars(appUrl('public/submit_report.php?inject_id=' . $injectId)) ?>">Write a report for this incident</a>
          <?php endif; ?>
          <a href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">Open the live map</a>
        </div>
      </article>

      <section class="card" aria-labelledby="required-heading">
        <h2 id="required-heading">Required collaborators</h2>
        <?php if (!$required): ?>
          <p class="empty-state">No specific roles are required. Any relevant agency can respond.</p>
        <?php else: ?>
          <ul class="required-roles">
            <?php foreach ($required as $position): ?>
              <li>
                <strong><?= htmlspecialchars($position) ?></strong><?= in_array($position, $myPositions, true) ? ' <span class="sector-tag">Your role</span>' : '' ?>
                <?php if (!$holdersByPosition[$position]): ?>
                  <span class="vacant-flag">Vacant role</span>
                <?php endif; ?>
                <?php foreach ($holdersByPosition[$position] as $holder): ?>
                  <span class="person-chip"><?= avatarHtml($holder, 'sm') ?> <?= htmlspecialchars($holder['full_name']) ?> · <?= htmlspecialchars(presenceLabel($holder['presence'])) ?>
                    <?php if ((int)$holder['id'] !== (int)$user['id']): ?> · <a href="<?= htmlspecialchars(appUrl('public/messages.php?recipient_type=individual&recipient_id=' . (int)$holder['id'])) ?>">Message</a><?php endif; ?>
                  </span>
                <?php endforeach; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>

      <section class="card" id="incident-chat" aria-labelledby="incident-chat-heading">
        <h2 id="incident-chat-heading">Incident thread</h2>
        <p class="form-note">Coordinate on this incident. Required roles and everyone who posts here are notified of new messages; use @Name or @Role to mention someone.</p>
        <?php if (count($threadMessages) >= 30): ?><p><button type="button" class="link-button" id="incident-chat-older">Load older messages</button></p><?php endif; ?>
        <div class="dispatch-feed" role="log" aria-live="polite" aria-label="Incident thread messages" data-live-chat data-chat-channel="incident" data-chat-inject-id="<?= (int)$injectId ?>" data-chat-scope="<?= htmlspecialchars(chatChangeScope('incident', $injectId)) ?>" data-chat-older="#incident-chat-older">
          <?php if (!$threadMessages): ?><p class="empty-state">No messages yet. Start the coordination here.</p><?php endif; ?>
          <?php foreach ($threadMessages as $message): ?>
            <?php $badge = chatRoleBadge($message['role'] ?? null); ?>
            <article class="dispatch-entry <?= $badge['class'] ?>" data-message-id="<?= (int)$message['id'] ?>">
              <div class="dispatch-meta"><span class="dispatch-time"><?= htmlspecialchars($message['created_at']) ?></span><span class="dispatch-role-pill"><?= htmlspecialchars($badge['label']) ?> · Incident thread</span></div>
              <div class="dispatch-thread"><strong><span class="role-icon" aria-hidden="true"><?= htmlspecialchars($badge['icon']) ?></span><?= htmlspecialchars($message['sender_name']) ?></strong><p><?= htmlspecialchars($message['message']) ?></p></div>
            </article>
          <?php endforeach; ?>
        </div>
        <?php if ($threadLock): ?><p class="error"><?= htmlspecialchars($threadLock) ?></p><?php endif; ?>
        <form method="post" action="<?= htmlspecialchars(appUrl('public/post_message.php')) ?>" class="dispatch-composer" data-submit-once>
          <?= csrfField() ?>
          <input type="hidden" name="message_nonce" value="<?= htmlspecialchars($threadNonce) ?>">
          <input type="hidden" name="channel" value="incident">
          <input type="hidden" name="inject_id" value="<?= (int)$injectId ?>">
          <label for="incident-chat-message">Message</label>
          <textarea id="incident-chat-message" name="message" rows="2" required <?= $threadLock ? 'disabled' : '' ?>></textarea>
          <button type="submit" <?= $threadLock ? 'disabled' : '' ?>>Post to thread</button>
        </form>
      </section>

      <section class="card" aria-labelledby="incident-reports-heading">
        <h2 id="incident-reports-heading">Reports on this incident</h2>
        <?php if (!$incidentReports): ?><p class="empty-state">No reports you can see yet.</p><?php endif; ?>
        <ul class="tag-report-list">
          <?php foreach ($incidentReports as $report): ?>
            <li>
              <a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$report['id'])) ?>"><?= htmlspecialchars($report['title']) ?></a>
              <small><?= htmlspecialchars((string)$report['submitted_by_name']) ?><?= !empty($report['submitter_position']) ? ' · ' . htmlspecialchars($report['submitter_position']) : '' ?> · <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span></small>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>
