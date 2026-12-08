<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin', 'red_team']);

function one(PDO $pdo, string $sql): int {
    return (int)$pdo->query($sql)->fetchColumn();
}

function debriefRows(PDO $pdo, string $sql, array $params = []): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

$selectedDay = (string)($_GET['day'] ?? 'all');
$dayFilter = $selectedDay === 'all' ? null : max(1, min(5, (int)$selectedDay));
$counts = [
    'reports' => one($pdo, 'SELECT COUNT(*) FROM reports'),
    'accepted' => one($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'accepted'"),
    'needs_revision' => one($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'needs_revision'"),
    'rejected' => one($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'rejected'"),
    'finalized' => one($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'finalized'"),
    'injects' => one($pdo, 'SELECT COUNT(*) FROM map_injects'),
    'timeline' => one($pdo, 'SELECT COUNT(*) FROM timeline_events'),
    'chats' => one($pdo, 'SELECT COUNT(*) FROM chat_messages'),
    'reflections' => one($pdo, 'SELECT COUNT(*) FROM student_reflections'),
];
$rubricAvg = $pdo->query('SELECT AVG(score / max_score * 100) FROM report_rubric_score_items')->fetchColumn();
// Reflections and AARs by participant group, so red team submissions can be
// reported on separately.
$submissionGroup = in_array($_GET['group'] ?? '', ['student', 'red_team'], true) ? (string)$_GET['group'] : '';
$groupSummary = $pdo->query("SELECT u.role,
        COUNT(DISTINCT u.id) AS participants,
        (SELECT COUNT(*) FROM student_reflections sr JOIN users ru ON ru.id = sr.user_id WHERE ru.role = u.role) AS reflections,
        (SELECT COUNT(*) FROM reports r JOIN users au ON au.id = r.user_id WHERE au.role = u.role AND r.report_type = 'aar' AND r.status <> 'draft') AS aars
    FROM users u WHERE u.role IN ('student', 'red_team') AND u.is_suspended = 0 GROUP BY u.role ORDER BY u.role")->fetchAll();
$groupSubmissions = [];
if ($submissionGroup !== '') {
    $stmt = $pdo->prepare("SELECT 'reflection' AS kind, sr.id, u.full_name, u.position, sr.reflection_day AS day, COALESCE(sr.updated_at, sr.created_at) AS submitted_at FROM student_reflections sr JOIN users u ON u.id = sr.user_id WHERE u.role = ?
        UNION ALL
        SELECT 'aar' AS kind, r.id, u.full_name, u.position, r.report_day AS day, COALESCE(r.updated_at, r.created_at) AS submitted_at FROM reports r JOIN users u ON u.id = r.user_id WHERE u.role = ? AND r.report_type = 'aar' AND r.status <> 'draft'
        ORDER BY full_name, kind, day");
    $stmt->execute([$submissionGroup, $submissionGroup]);
    $groupSubmissions = $stmt->fetchAll();
}
$engagement = $pdo->query("SELECT users.full_name, users.position, COALESCE(SUM(point_events.points), 0) AS points FROM users LEFT JOIN point_events ON point_events.user_id = users.id WHERE users.role IN ('student', 'red_team') AND users.is_suspended = 0 GROUP BY users.id, users.full_name, users.position ORDER BY points DESC, users.full_name ASC LIMIT 10")->fetchAll();
$timeline = $pdo->query('SELECT title, description, created_at FROM timeline_events ORDER BY created_at ASC LIMIT 50')->fetchAll();
$injects = $pdo->query('SELECT title, description, release_day, location FROM map_injects ORDER BY release_day ASC, created_at ASC LIMIT 50')->fetchAll();
$chatVolume = $pdo->query('SELECT channel, COUNT(*) AS total FROM chat_messages GROUP BY channel ORDER BY total DESC')->fetchAll();
$reportsByStatus = $pdo->query('SELECT status, COUNT(*) AS total FROM reports GROUP BY status ORDER BY total DESC')->fetchAll();
$storyParams = $dayFilter === null ? [] : [$dayFilter];
$storyItems = debriefRows($pdo, "
    SELECT 'news' AS story_type, release_day AS story_day, headline AS title, body AS body, COALESCE(source_date, DATE(published_at)) AS story_date, published_at AS created_at
    FROM news_items
    UNION ALL
    SELECT 'inject' AS story_type, release_day AS story_day, title, CONCAT(description, ' Location: ', location) AS body, DATE(created_at) AS story_date, created_at
    FROM map_injects
    UNION ALL
    SELECT 'report' AS story_type, COALESCE(report_day, 1) AS story_day, title, body, DATE(created_at) AS story_date, created_at
    FROM reports
", []);
$timelineStory = $pdo->query('SELECT title, description AS body, created_at FROM timeline_events ORDER BY created_at ASC LIMIT 100')->fetchAll();
foreach ($timelineStory as $event) {
    $text = (string)$event['title'] . ' ' . (string)$event['body'];
    $storyDay = preg_match('/day\s+([1-5])/i', $text, $matches) ? (int)$matches[1] : 1;
    $storyItems[] = [
        'story_type' => 'timeline',
        'story_day' => $storyDay,
        'title' => $event['title'],
        'body' => $event['body'],
        'story_date' => substr((string)$event['created_at'], 0, 10),
        'created_at' => $event['created_at'],
    ];
}
$storyItems = array_values(array_filter($storyItems, static function ($item) use ($dayFilter) {
    return $dayFilter === null || (int)$item['story_day'] === $dayFilter;
}));
usort($storyItems, static function ($a, $b) {
    return strcmp((string)$a['created_at'], (string)$b['created_at']);
});
$storyItems = array_slice($storyItems, 0, 100);
$keyFeedback = debriefRows($pdo, 'SELECT rf.reviewer_name, rf.feedback, rf.created_at, reports.title AS report_title, reports.status, reports.report_day FROM report_feedback rf LEFT JOIN reports ON reports.id = rf.report_id ' . ($dayFilter === null ? '' : 'WHERE reports.report_day = ? ') . 'ORDER BY rf.created_at ASC LIMIT 50', $storyParams);
$chatBySector = $pdo->query('SELECT channel, COUNT(*) AS total, MIN(created_at) AS first_message, MAX(created_at) AS last_message FROM chat_messages GROUP BY channel ORDER BY total DESC')->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Debrief Dashboard</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div><h1>Debrief Dashboard</h1><p>Exercise outcomes and participation summary</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="metric-strip debrief-metrics">
      <article><span>Reports</span><strong><?= $counts['reports'] ?></strong><small><?= $counts['accepted'] ?> accepted · <?= $counts['rejected'] ?> rejected · <?= $counts['finalized'] ?> finalized</small></article>
      <article><span>Map Incidents</span><strong><?= $counts['injects'] ?></strong><small>scenario flags</small></article>
      <article><span>Timeline</span><strong><?= $counts['timeline'] ?></strong><small>events</small></article>
      <article><span>Chat Volume</span><strong><?= $counts['chats'] ?></strong><small>messages</small></article>
      <article><span>Rubric Average</span><strong><?= $rubricAvg !== null ? number_format((float)$rubricAvg, 0) . '%' : 'N/A' ?></strong><small>configured rubric</small></article>
      <article><span>Reflections</span><strong><?= $counts['reflections'] ?></strong><small>submitted</small></article>
    </section>
    <section class="card" id="submissions-by-group" aria-labelledby="submissions-by-group-heading">
      <div class="panel-heading">
        <h2 id="submissions-by-group-heading">Reflections and AARs by group</h2>
        <nav class="inline-actions" aria-label="Filter by group">
          <a href="<?= htmlspecialchars(appUrl('public/debrief_dashboard.php?group=student#submissions-by-group')) ?>" <?= $submissionGroup === 'student' ? 'aria-current="page"' : '' ?>>Students</a>
          <a href="<?= htmlspecialchars(appUrl('public/debrief_dashboard.php?group=red_team#submissions-by-group')) ?>" <?= $submissionGroup === 'red_team' ? 'aria-current="page"' : '' ?>>Red team</a>
          <?php if ($submissionGroup !== ''): ?><a href="<?= htmlspecialchars(appUrl('public/debrief_dashboard.php#submissions-by-group')) ?>">Clear</a><?php endif; ?>
        </nav>
      </div>
      <div class="table-scroll">
        <table class="points-table">
          <thead><tr><th scope="col">Group</th><th scope="col">Participants</th><th scope="col">Daily reflections</th><th scope="col">AARs submitted</th></tr></thead>
          <tbody>
            <?php foreach ($groupSummary as $row): ?>
              <tr><th scope="row"><?= $row['role'] === 'red_team' ? 'Red team' : 'Students' ?></th><td><?= (int)$row['participants'] ?></td><td><?= (int)$row['reflections'] ?></td><td><?= (int)$row['aars'] ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($submissionGroup !== ''): ?>
        <h3><?= $submissionGroup === 'red_team' ? 'Red team' : 'Student' ?> submissions</h3>
        <?php if (!$groupSubmissions): ?><p class="empty-state">No reflections or AARs yet.</p><?php endif; ?>
        <ul class="tag-report-list">
          <?php foreach ($groupSubmissions as $item): ?>
            <?php $isAdminViewer = ($user['role'] ?? '') === 'admin'; ?>
            <li>
              <span><strong><?= htmlspecialchars($item['full_name']) ?></strong> · <?= htmlspecialchars((string)$item['position']) ?> · <?= $item['kind'] === 'aar' ? 'After Action Report' : 'Day ' . (int)$item['day'] . ' reflection' ?></span>
              <?php if ($item['kind'] === 'aar'): ?><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$item['id'])) ?>">Open</a><?php elseif ($isAdminViewer): ?><a href="<?= htmlspecialchars(appUrl('public/reflection_view.php?id=' . (int)$item['id'])) ?>">Open</a><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php if (($user['role'] ?? '') === 'admin'): ?><p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_export.php?dataset=student_reflections&group=' . urlencode($submissionGroup))) ?>">Download these reflections (CSV)</a></p><?php endif; ?>
      <?php endif; ?>
    </section>
    <section class="card debrief-print-controls">
      <div class="panel-heading">
        <h2>Timeline Scrubber</h2>
        <button type="button" onclick="window.print()">Export Debrief PDF</button>
      </div>
      <div class="day-scrubber" role="navigation" aria-label="Debrief day filter">
        <a class="<?= $selectedDay === 'all' ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('public/debrief_dashboard.php')) ?>">All Days</a>
        <?php for ($day = 1; $day <= 5; $day++): ?>
          <a class="<?= $selectedDay === (string)$day ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('public/debrief_dashboard.php?day=' . $day)) ?>">Day <?= $day ?></a>
        <?php endfor; ?>
      </div>
    </section>
    <section class="dashboard-panel panel-full debrief-story-panel">
      <div class="panel-heading">
        <h2>Exercise Story<?= $dayFilter === null ? '' : ' · Day ' . (int)$dayFilter ?></h2>
        <span class="status-badge status-submitted"><?= count($storyItems) ?> moments</span>
      </div>
      <div class="story-timeline">
        <?php if (!$storyItems): ?><p class="empty-state">No story moments match this day.</p><?php endif; ?>
        <?php foreach ($storyItems as $item): ?>
          <article class="story-moment story-<?= htmlspecialchars($item['story_type']) ?>">
            <span><?= htmlspecialchars(strtoupper($item['story_type'])) ?></span>
            <div>
              <strong>Day <?= (int)$item['story_day'] ?> · <?= htmlspecialchars($item['title']) ?></strong>
              <p><?= htmlspecialchars(substr((string)$item['body'], 0, 260)) ?><?= strlen((string)$item['body']) > 260 ? '...' : '' ?></p>
              <small><?= htmlspecialchars((string)$item['created_at']) ?></small>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <h2>Reports by Status</h2>
        <div class="feed-list dashboard-scroll-feed">
          <?php foreach ($reportsByStatus as $row): ?><div class="feed-item"><strong><?= htmlspecialchars(reportStatusLabel($row['status'])) ?></strong><p><?= (int)$row['total'] ?></p></div><?php endforeach; ?>
        </div>
      </article>
      <article class="dashboard-panel">
        <h2>Chat by Channel</h2>
        <div class="feed-list dashboard-scroll-feed">
          <?php foreach ($chatVolume as $row): ?><div class="feed-item"><strong><?= htmlspecialchars(CHAT_CHANNELS[$row['channel']] ?? $row['channel']) ?></strong><p><?= (int)$row['total'] ?> messages</p></div><?php endforeach; ?>
        </div>
      </article>
      <article class="dashboard-panel">
        <h2>Chat Volume By Sector</h2>
        <div class="feed-list dashboard-scroll-feed">
          <?php foreach ($chatBySector as $row): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars(CHAT_CHANNELS[$row['channel']] ?? $row['channel']) ?></strong>
              <p><?= (int)$row['total'] ?> messages</p>
              <small><?= htmlspecialchars((string)$row['first_message']) ?> to <?= htmlspecialchars((string)$row['last_message']) ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
      <article class="dashboard-panel">
        <h2>Engagement Leaders</h2>
        <div class="feed-list dashboard-scroll-feed">
          <?php foreach ($engagement as $row): ?><div class="feed-item"><strong><?= htmlspecialchars($row['full_name']) ?></strong><p><?= (int)$row['points'] ?> points</p><small><?= htmlspecialchars($row['position']) ?></small></div><?php endforeach; ?>
        </div>
      </article>
      <article class="dashboard-panel panel-wide">
        <h2>Timeline + Incidents</h2>
        <div class="feed-list scroll-feed">
          <?php foreach ($timeline as $event): ?><div class="feed-item"><strong><?= htmlspecialchars($event['title']) ?></strong><p><?= htmlspecialchars($event['description']) ?></p><small><?= htmlspecialchars($event['created_at']) ?></small></div><?php endforeach; ?>
          <?php foreach ($injects as $inject): ?><div class="feed-item"><strong>Inject: <?= htmlspecialchars($inject['title']) ?></strong><p><?= htmlspecialchars($inject['description']) ?></p><small>Day <?= (int)$inject['release_day'] ?> · <?= htmlspecialchars($inject['location']) ?></small></div><?php endforeach; ?>
        </div>
      </article>
      <article class="dashboard-panel panel-wide">
        <h2>Key Decisions And Feedback Moments</h2>
        <div class="feed-list scroll-feed">
          <?php if (!$keyFeedback): ?><p class="empty-state">No review feedback moments match this view.</p><?php endif; ?>
          <?php foreach ($keyFeedback as $item): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars($item['report_title'] ?: 'Report feedback') ?></strong>
              <p><?= htmlspecialchars($item['feedback']) ?></p>
              <small>Day <?= $item['report_day'] ? (int)$item['report_day'] : 'N/A' ?> · <?= htmlspecialchars(reportStatusLabel((string)$item['status'])) ?> · <?= htmlspecialchars($item['reviewer_name']) ?> · <?= htmlspecialchars($item['created_at']) ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
</body>
</html>
