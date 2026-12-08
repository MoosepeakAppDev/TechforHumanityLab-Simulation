<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin', 'red_team']);
$currentDay = getCurrentSimulationDay($pdo);
$sectors = sectorLabels();
$roleLabels = $auth->getRoles();

function scalarQuery(PDO $pdo, string $sql, array $params = []): int {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function commandRoleMetrics(PDO $pdo, string $role): array {
    $label = $role === 'admin' ? 'Administrators' : 'Red Team';
    $chatChannel = $role === 'red_team' ? 'red_team_ops' : 'all';
    $users = scalarQuery($pdo, 'SELECT COUNT(*) FROM users WHERE role = ? AND is_suspended = 0', [$role]);
    $online = scalarQuery($pdo, 'SELECT COUNT(*) FROM users WHERE role = ? AND is_suspended = 0 AND last_seen_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$role]);
    $chatMessages = scalarQuery($pdo, 'SELECT COUNT(*) FROM chat_messages cm JOIN users u ON u.id = cm.user_id WHERE u.role = ?', [$role]);
    $privateMessages = scalarQuery($pdo, 'SELECT COUNT(*) FROM private_messages pm JOIN users u ON u.id = pm.sender_id WHERE u.role = ?', [$role]);

    if ($role === 'admin') {
        return [
            'label' => $label,
            'chat_channel' => $chatChannel,
            'users' => $users,
            'online' => $online,
            'chat_messages' => $chatMessages,
            'private_messages' => $privateMessages,
            'action_label' => 'Control Actions',
            'action_count' => scalarQuery($pdo, "SELECT COUNT(*) FROM activity_events WHERE actor_role = 'admin' AND event_type IN ('simulation_day_changed', 'simulation_state_changed', 'map_inject_added', 'map_inject_updated', 'map_inject_removed', 'news_scheduled', 'news_imported', 'teacher_broadcast_sent', 'backup_restored', 'simulation_reset')"),
            'detail_label' => 'Broadcasts',
            'detail_count' => scalarQuery($pdo, 'SELECT COUNT(*) FROM broadcast_messages'),
        ];
    }

    return [
        'label' => $label,
        'chat_channel' => $chatChannel,
        'users' => $users,
        'online' => $online,
        'chat_messages' => $chatMessages,
        'private_messages' => $privateMessages,
        'action_label' => 'Review Actions',
        'action_count' => scalarQuery($pdo, "SELECT COUNT(*) FROM activity_events WHERE actor_role = 'red_team' AND event_type IN ('report_reviewed', 'report_feedback')"),
        'detail_label' => 'Rubric Scores',
        'detail_count' => scalarQuery($pdo, 'SELECT COUNT(*) FROM report_rubric_scores rs JOIN users u ON u.id = rs.reviewer_id WHERE u.role = ?', [$role]),
    ];
}

$commandRoles = [
    'admin' => commandRoleMetrics($pdo, 'admin'),
    'red_team' => commandRoleMetrics($pdo, 'red_team'),
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Team / Sector Dashboard</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div><h1>Team / Sector Dashboard</h1><p>Coordination by role category</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="dashboard-grid command-role-grid">
      <?php foreach ($commandRoles as $role => $metrics): ?>
        <article class="dashboard-panel">
          <div class="panel-heading">
            <h2><?= htmlspecialchars($metrics['label']) ?></h2>
            <a href="<?= htmlspecialchars(appUrl('public/chat.php?channel=' . urlencode($metrics['chat_channel']))) ?>">Chat</a>
          </div>
          <div class="control-grid">
            <div><span>Users</span><strong><?= (int)$metrics['users'] ?></strong><small><?= htmlspecialchars($roleLabels[$role] ?? $role) ?> accounts</small></div>
            <div><span>Online</span><strong><?= (int)$metrics['online'] ?></strong><small>last 15 minutes</small></div>
            <div><span>Chats</span><strong><?= (int)$metrics['chat_messages'] ?></strong><small>messages sent</small></div>
            <div><span>Private Messages</span><strong><?= (int)$metrics['private_messages'] ?></strong><small>messages sent</small></div>
            <div><span><?= htmlspecialchars($metrics['action_label']) ?></span><strong><?= (int)$metrics['action_count'] ?></strong><small>logged actions</small></div>
            <div><span><?= htmlspecialchars($metrics['detail_label']) ?></span><strong><?= (int)$metrics['detail_count'] ?></strong><small><?= $role === 'admin' ? 'sent by instructors' : 'submitted by reviewers' ?></small></div>
          </div>
        </article>
      <?php endforeach; ?>
    </section>

    <section class="dashboard-grid">
      <?php foreach ($sectors as $channel => $label): ?>
        <?php
          $reports = scalarQuery($pdo, 'SELECT COUNT(*) FROM reports WHERE submitter_sector = ?', [$label]);
          $accepted = scalarQuery($pdo, "SELECT COUNT(*) FROM reports WHERE submitter_sector = ? AND status = 'accepted'", [$label]);
          $needsRevision = scalarQuery($pdo, "SELECT COUNT(*) FROM reports WHERE submitter_sector = ? AND status = 'needs_revision'", [$label]);
          $chats = scalarQuery($pdo, 'SELECT COUNT(*) FROM chat_messages WHERE channel = ?', [$channel]);
          $online = 0;
          $sectorUsers = $pdo->query('SELECT position, last_seen_at FROM users WHERE role = "student" AND is_suspended = 0')->fetchAll();
          foreach ($sectorUsers as $sectorUser) {
              if (positionSectorChannel($pdo, (string)$sectorUser['position']) === $channel && !empty($sectorUser['last_seen_at']) && strtotime($sectorUser['last_seen_at']) >= time() - 900) {
                  $online++;
              }
          }
          $releasedInjects = scalarQuery($pdo, 'SELECT COUNT(*) FROM map_injects WHERE release_day <= ?', [$currentDay]);
          $answeredInjects = scalarQuery($pdo, 'SELECT COUNT(DISTINCT mi.id) FROM map_injects mi JOIN reports r ON r.report_day >= mi.release_day AND r.submitter_sector = ? WHERE mi.release_day <= ?', [$label, $currentDay]);
          $unanswered = max(0, $releasedInjects - $answeredInjects);
        ?>
        <article class="dashboard-panel">
          <div class="panel-heading">
            <h2><?= htmlspecialchars($label) ?></h2>
            <a href="<?= htmlspecialchars(appUrl('public/chat.php?channel=' . urlencode($channel))) ?>">Chat</a>
          </div>
          <div class="control-grid">
            <div><span>Reports</span><strong><?= $reports ?></strong><small><?= $accepted ?> accepted · <?= $needsRevision ?> needs revision</small></div>
            <div><span>Chats</span><strong><?= $chats ?></strong><small>coordination posts</small></div>
            <div><span>Online</span><strong><?= $online ?></strong><small>last 15 minutes</small></div>
            <div><span>Unanswered Injects</span><strong><?= $unanswered ?></strong><small>released injects without later sector report</small></div>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  </main>
</body>
</html>
