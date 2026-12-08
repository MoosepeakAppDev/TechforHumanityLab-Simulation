<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$query = trim((string)($_GET['q'] ?? ''));
$typeFilter = trim((string)($_GET['type'] ?? 'all'));
$isInstructor = in_array($user['role'] ?? '', ['admin', 'red_team'], true);
$currentDay = getCurrentSimulationDay($pdo);
$results = [
    'pages' => [],
    'people' => [],
    'incidents' => [],
    'reports' => [],
    'news' => [],
    'timeline' => [],
    'chat' => [],
    'messages' => [],
    'notifications' => [],
    'activity' => [],
    'media' => [],
    'alerts' => [],
    'notes' => [],
];
$searchError = '';

function searchExcerpt(?string $text, int $limit = 145): string {
    $text = trim(preg_replace('/\s+/', ' ', (string)$text));
    if ($text === '') {
        return '';
    }

    if (strlen($text) <= $limit) {
        return $text;
    }

    return rtrim(substr($text, 0, $limit - 1)) . '...';
}

function searchHighlight(string $text, string $query): string {
    $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $query = trim($query);
    if ($query === '') {
        return $escaped;
    }

    return preg_replace('/(' . preg_quote(htmlspecialchars($query, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '/') . ')/i', '<mark>$1</mark>', $escaped) ?? $escaped;
}

function searchPageCatalog(array $user): array {
    $role = $user['role'] ?? '';
    $pages = [
        ['Dashboard', 'Home base for the current simulation.', 'public/home.php', ['student', 'red_team', 'admin']],
        ['Reports', 'Browse and submit simulation reports.', 'public/reports.php', ['student', 'red_team', 'admin']],
        ['Live Map', 'Released map incidents and live injects.', 'public/map_live.php', ['student', 'red_team', 'admin']],
        ['Chat', 'Operational chat channels.', 'public/chat.php', ['student', 'red_team', 'admin']],
        ['News', 'Released scenario news items.', 'public/news.php', ['student', 'red_team', 'admin']],
        ['Timeline', 'Scenario timeline events.', 'public/timeline.php', ['student', 'red_team', 'admin']],
        ['Briefing', 'Exercise briefing and context.', 'public/briefing.php', ['student', 'red_team', 'admin']],
        ['Status Board', 'Shared operational status.', 'public/status_board.php', ['student', 'red_team', 'admin']],
        ['Help', 'Simulation help and support.', 'public/help.php', ['student', 'red_team', 'admin']],
        ['Messages', 'Private message inbox and threads.', 'public/messages.php', ['student', 'red_team', 'admin']],
        ['Notifications', 'Personal notification center.', 'public/notifications.php', ['student', 'red_team', 'admin']],
        ['Task Checklist', 'Student progress checklist.', 'public/student_tasks.php', ['student']],
        ['My Reports', 'Your report drafts and submissions.', 'public/my_reports.php', ['student']],
        ['Reflection', 'Student reflection submission.', 'public/reflection.php', ['student']],
        ['Control Center', 'Simulation controls and current day settings.', 'public/simulation_control.php', ['admin']],
        ['Review Reports', 'Instructor review queue.', 'public/review_reports.php', ['red_team', 'admin']],
        ['Instructor Alerts', 'Open platform and simulation alerts.', 'public/instructor_alerts.php', ['red_team', 'admin']],
        ['Gradebook', 'Student scoring and participation records.', 'public/gradebook.php', ['admin']],
        ['Broadcast', 'Send messages to simulation participants.', 'public/broadcast.php', ['admin']],
        ['Presence', 'Participant presence and last seen status.', 'public/presence.php', ['red_team', 'admin']],
        ['Media Library', 'Uploaded exercise media and attachments.', 'public/media_library.php', ['red_team', 'admin']],
        ['Observer Notes', 'Instructor observation notes.', 'public/observer_notes.php', ['admin']],
        ['Audit Log', 'Administrative audit trail.', 'public/audit_log.php', ['admin']],
        ['System Health', 'Deployment and runtime health checks.', 'public/system_health.php', ['admin']],
    ];

    return array_values(array_filter($pages, static function (array $page) use ($role): bool {
        return in_array($role, $page[3], true);
    }));
}

function matchesSearchPage(array $page, string $query): bool {
    $haystack = strtolower($page[0] . ' ' . $page[1]);
    return str_contains($haystack, strtolower($query));
}

if ($query !== '' && strlen($query) < 2) {
    $searchError = 'Enter at least two characters to search.';
} elseif ($query !== '') {
    $like = '%' . $query . '%';
    $results['pages'] = array_slice(array_values(array_filter(searchPageCatalog($user), static function (array $page) use ($query): bool {
        return matchesSearchPage($page, $query);
    })), 0, 20);

    $stmt = $pdo->prepare('SELECT id, full_name, role, position FROM users WHERE is_suspended = 0 AND (full_name LIKE ? OR email LIKE ? OR position LIKE ?) ORDER BY full_name ASC LIMIT 20');
    $stmt->execute([$like, $like, $like]);
    $results['people'] = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT mi.id, mi.title, mi.description, mi.location, mi.release_day FROM map_injects mi WHERE mi.release_day <= ? AND mi.is_cleared = 0 AND (mi.title LIKE ? OR mi.description LIKE ? OR mi.location LIKE ?) ORDER BY mi.release_day DESC, mi.created_at DESC LIMIT 20');
    $stmt->execute([$currentDay, $like, $like, $like]);
    $results['incidents'] = $stmt->fetchAll();

    $reportSql = 'SELECT reports.id, reports.title, reports.body, reports.status, reports.report_day, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name FROM reports LEFT JOIN users ON users.id = reports.user_id WHERE (reports.title LIKE ? OR reports.body LIKE ? OR reports.submitter_position LIKE ?)';
    $reportParams = [$like, $like, $like];
    if (!$isInstructor) {
        $reportSql .= " AND (reports.status IN ('accepted', 'finalized') OR reports.user_id = ? OR (reports.user_id IS NULL AND reports.submitted_by_name = ?))";
        $reportParams[] = (int)$user['id'];
        $reportParams[] = (string)$user['full_name'];
    }
    $reportSql .= ' ORDER BY reports.created_at DESC LIMIT 20';
    $stmt = $pdo->prepare($reportSql);
    $stmt->execute($reportParams);
    $results['reports'] = $stmt->fetchAll();

    $newsSql = 'SELECT id, headline, body, release_day FROM news_items WHERE release_day <= ? AND (headline LIKE ? OR body LIKE ?)';
    $newsParams = [$currentDay, $like, $like];
    if ($isInstructor) {
        $newsSql = 'SELECT id, headline, body, release_day FROM news_items WHERE (headline LIKE ? OR body LIKE ?)';
        $newsParams = [$like, $like];
    }
    $newsSql .= ' ORDER BY release_day DESC, published_at DESC LIMIT 20';
    $stmt = $pdo->prepare($newsSql);
    $stmt->execute($newsParams);
    $results['news'] = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT id, title, description, created_at FROM timeline_events WHERE title LIKE ? OR description LIKE ? ORDER BY created_at DESC LIMIT 20');
    $stmt->execute([$like, $like]);
    $results['timeline'] = $stmt->fetchAll();

    $availableChannels = array_keys(array_filter(CHAT_CHANNELS, static function ($label, $channel) use ($pdo, $user): bool {
        return canAccessChatChannelForUser($pdo, $user, $channel);
    }, ARRAY_FILTER_USE_BOTH));
    if ($availableChannels) {
        $placeholders = implode(',', array_fill(0, count($availableChannels), '?'));
        $stmt = $pdo->prepare("SELECT cm.id, cm.sender_name, cm.message, cm.channel, cm.created_at FROM chat_messages cm WHERE cm.channel IN ($placeholders) AND (cm.sender_name LIKE ? OR cm.message LIKE ?) ORDER BY cm.created_at DESC LIMIT 20");
        $stmt->execute(array_merge($availableChannels, [$like, $like]));
        $results['chat'] = $stmt->fetchAll();
    }

    $stmt = $pdo->prepare('SELECT pm.id, pm.subject, pm.body, pm.created_at, sender.full_name AS sender_name, recipient.full_name AS recipient_name FROM private_messages pm JOIN users sender ON sender.id = pm.sender_id JOIN users recipient ON recipient.id = pm.recipient_id WHERE (pm.sender_id = ? OR pm.recipient_id = ?) AND (pm.subject LIKE ? OR pm.body LIKE ? OR sender.full_name LIKE ? OR recipient.full_name LIKE ?) ORDER BY pm.created_at DESC LIMIT 20');
    $stmt->execute([(int)$user['id'], (int)$user['id'], $like, $like, $like, $like]);
    $results['messages'] = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT id, title, body, related_url, is_read, created_at FROM notifications WHERE user_id = ? AND (title LIKE ? OR body LIKE ?) ORDER BY created_at DESC LIMIT 20');
    $stmt->execute([(int)$user['id'], $like, $like]);
    $results['notifications'] = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT id, event_type, title, body, actor_name, related_url, created_at FROM activity_events WHERE title LIKE ? OR body LIKE ? OR actor_name LIKE ? OR event_type LIKE ? ORDER BY created_at DESC LIMIT 20');
    $stmt->execute([$like, $like, $like, $like]);
    $results['activity'] = $stmt->fetchAll();

    if ($isInstructor) {
        $stmt = $pdo->prepare('SELECT id, title, alt_text, media_type, uploaded_by_name, created_at FROM media_library WHERE title LIKE ? OR alt_text LIKE ? OR media_type LIKE ? OR uploaded_by_name LIKE ? ORDER BY created_at DESC LIMIT 20');
        $stmt->execute([$like, $like, $like, $like]);
        $results['media'] = $stmt->fetchAll();

        $stmt = $pdo->prepare('SELECT id, title, body, severity, related_url, is_resolved, created_at FROM instructor_alerts WHERE title LIKE ? OR body LIKE ? OR alert_type LIKE ? OR severity LIKE ? ORDER BY is_resolved ASC, created_at DESC LIMIT 20');
        $stmt->execute([$like, $like, $like, $like]);
        $results['alerts'] = $stmt->fetchAll();
    }

    if (($user['role'] ?? '') === 'admin') {
        $stmt = $pdo->prepare('SELECT id, target_type, target_label, note, simulation_day, created_at FROM observer_notes WHERE target_type LIKE ? OR target_label LIKE ? OR note LIKE ? ORDER BY created_at DESC LIMIT 20');
        $stmt->execute([$like, $like, $like]);
        $results['notes'] = $stmt->fetchAll();
    }
}

$totalResults = array_sum(array_map('count', $results));
$roleLabels = $auth->getRoles();
$sections = [
    'pages' => 'Pages',
    'people' => 'People',
    'incidents' => 'Incidents',
    'reports' => 'Reports',
    'news' => 'News',
    'timeline' => 'Timeline',
    'chat' => 'Chat',
    'messages' => 'Messages',
    'notifications' => 'Notifications',
    'activity' => 'Activity',
    'media' => 'Media',
    'alerts' => 'Alerts',
    'notes' => 'Observer Notes',
];
if ($typeFilter !== 'all' && array_key_exists($typeFilter, $sections)) {
    foreach (array_keys($results) as $key) {
        if ($key !== $typeFilter) {
            $results[$key] = [];
        }
    }
    $totalResults = count($results[$typeFilter]);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Search</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Search</h1><p>Find pages, people, operations, messages, and records</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <form class="site-search-page" method="get">
      <label for="search-query">Search the simulation</label>
      <div class="search-input-row">
        <input id="search-query" type="search" name="q" value="<?= htmlspecialchars($query) ?>" placeholder="Page, person, incident, report, message, or record" autofocus>
        <select name="type" aria-label="Search result type">
          <option value="all" <?= $typeFilter === 'all' ? 'selected' : '' ?>>All</option>
          <?php foreach ($sections as $key => $label): ?>
            <option value="<?= htmlspecialchars($key) ?>" <?= $typeFilter === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit">Search</button>
      </div>
    </form>
    <?php if ($searchError): ?><p class="error"><?= htmlspecialchars($searchError) ?></p><?php endif; ?>
    <?php if ($query !== '' && !$searchError): ?>
      <p class="form-note"><?= $totalResults ?> result<?= $totalResults === 1 ? '' : 's' ?> for “<?= htmlspecialchars($query) ?>”.</p>
      <div class="search-results">
        <?php foreach ($sections as $key => $label): ?>
          <?php if (!$results[$key]) continue; ?>
          <section class="dashboard-panel">
            <h2><?= htmlspecialchars($label) ?></h2>
            <div class="feed-list">
              <?php foreach ($results[$key] as $item): ?>
                <article class="feed-item">
                  <?php if ($key === 'pages'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl($item[2])) ?>"><?= searchHighlight((string)$item[0], $query) ?></a></strong>
                    <p><?= searchHighlight((string)$item[1], $query) ?></p>
                  <?php elseif ($key === 'people'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . (int)$item['id'])) ?>"><?= searchHighlight((string)$item['full_name'], $query) ?></a></strong>
                    <p><?= htmlspecialchars($roleLabels[$item['role']] ?? $item['role']) ?> · <?= htmlspecialchars($item['position'] ?: 'No simulation role assigned') ?></p>
                  <?php elseif ($key === 'incidents'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/submit_report.php?inject_id=' . (int)$item['id'])) ?>"><?= searchHighlight((string)$item['title'], $query) ?></a></strong>
                    <p><?= searchHighlight(searchExcerpt((string)$item['description']), $query) ?></p>
                    <small>Day <?= (int)$item['release_day'] ?> · <?= htmlspecialchars($item['location']) ?></small>
                  <?php elseif ($key === 'reports'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$item['id'])) ?>"><?= searchHighlight((string)$item['title'], $query) ?></a></strong>
                    <p><?= searchHighlight(searchExcerpt((string)$item['body']), $query) ?></p>
                    <small><?= htmlspecialchars(reportStatusLabel($item['status'])) ?> · <?= htmlspecialchars($item['submitter_name'] ?: 'Unknown') ?></small>
                  <?php elseif ($key === 'news'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/news_article.php?id=' . (int)$item['id'])) ?>"><?= searchHighlight((string)$item['headline'], $query) ?></a></strong>
                    <p><?= searchHighlight(searchExcerpt((string)$item['body']), $query) ?></p>
                    <small>Day <?= (int)$item['release_day'] ?></small>
                  <?php elseif ($key === 'timeline'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/timeline.php')) ?>"><?= htmlspecialchars($item['title']) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['description'])) ?></p>
                    <small><?= htmlspecialchars($item['created_at']) ?></small>
                  <?php elseif ($key === 'chat'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/chat.php?channel=' . urlencode((string)$item['channel']))) ?>"><?= htmlspecialchars($item['sender_name']) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['message'])) ?></p>
                    <small><?= htmlspecialchars(CHAT_CHANNELS[$item['channel']] ?? $item['channel']) ?> · <?= htmlspecialchars($item['created_at']) ?></small>
                  <?php elseif ($key === 'messages'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/messages.php')) ?>"><?= htmlspecialchars($item['subject']) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['body'])) ?></p>
                    <small><?= htmlspecialchars($item['sender_name']) ?> to <?= htmlspecialchars($item['recipient_name']) ?> · <?= htmlspecialchars($item['created_at']) ?></small>
                  <?php elseif ($key === 'notifications'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl($item['related_url'] ?: 'public/notifications.php')) ?>"><?= htmlspecialchars($item['title']) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['body'])) ?></p>
                    <small><?= ((int)$item['is_read'] === 1) ? 'Read' : 'Unread' ?> · <?= htmlspecialchars($item['created_at']) ?></small>
                  <?php elseif ($key === 'activity'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl($item['related_url'] ?: 'public/activity.php')) ?>"><?= htmlspecialchars($item['title']) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['body'])) ?></p>
                    <small><?= htmlspecialchars($item['actor_name'] ?: $item['event_type']) ?> · <?= htmlspecialchars($item['created_at']) ?></small>
                  <?php elseif ($key === 'media'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/media_library.php')) ?>"><?= htmlspecialchars($item['title']) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['alt_text'])) ?></p>
                    <small><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$item['media_type']))) ?> · <?= htmlspecialchars($item['uploaded_by_name'] ?: 'Unknown') ?></small>
                  <?php elseif ($key === 'alerts'): ?>
                    <strong><a href="<?= htmlspecialchars(appUrl($item['related_url'] ?: 'public/instructor_alerts.php')) ?>"><?= htmlspecialchars($item['title']) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['body'])) ?></p>
                    <small><?= htmlspecialchars(ucfirst((string)$item['severity'])) ?> · <?= ((int)$item['is_resolved'] === 1) ? 'Resolved' : 'Open' ?></small>
                  <?php else: ?>
                    <strong><a href="<?= htmlspecialchars(appUrl('public/observer_notes.php')) ?>"><?= htmlspecialchars($item['target_label'] ?: ucwords(str_replace('_', ' ', (string)$item['target_type']))) ?></a></strong>
                    <p><?= htmlspecialchars(searchExcerpt((string)$item['note'])) ?></p>
                    <small><?= $item['simulation_day'] ? 'Day ' . (int)$item['simulation_day'] . ' · ' : '' ?><?= htmlspecialchars($item['created_at']) ?></small>
                  <?php endif; ?>
                </article>
              <?php endforeach; ?>
            </div>
          </section>
        <?php endforeach; ?>
        <?php if ($totalResults === 0): ?><p class="empty-state">No matching results were found.</p><?php endif; ?>
      </div>
    <?php endif; ?>
  </main>
</body>
</html>
