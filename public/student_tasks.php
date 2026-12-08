<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['student']);
$currentDay = getCurrentSimulationDay($pdo);
$currentState = getSimulationState($pdo);
$userId = (int)$user['id'];

function studentTaskCount(PDO $pdo, string $sql, array $params = []): int {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function taskState(bool $complete, bool $required = true): array {
    if (!$required) {
        return ['label' => 'Not Required', 'class' => 'status-draft'];
    }

    return $complete ? ['label' => 'Complete', 'class' => 'status-accepted'] : ['label' => 'Open', 'class' => 'status-needs_revision'];
}

$todayNews = studentTaskCount($pdo, 'SELECT COUNT(*) FROM news_items WHERE release_day = ?', [$currentDay]);
$releasedIncidents = studentTaskCount($pdo, 'SELECT COUNT(*) FROM map_injects WHERE release_day <= ?', [$currentDay]);
$chatToday = studentTaskCount($pdo, 'SELECT COUNT(*) FROM chat_messages WHERE user_id = ? AND DATE(created_at) = CURDATE()', [$userId]);
$revisionReports = studentTaskCount($pdo, 'SELECT COUNT(*) FROM reports WHERE (user_id = ? OR (user_id IS NULL AND submitted_by_name = ?)) AND status = "needs_revision"', [$userId, $user['full_name']]);
$dailyReflection = dailyReflectionForDay($pdo, $userId, $currentDay);
$aarCount = studentTaskCount($pdo, "SELECT COUNT(*) FROM reports WHERE user_id = ? AND report_type = 'aar' AND status <> 'draft'", [$userId]);
$aarDeadline = afterActionReportDeadline($pdo);

$tasks = [
    [
        'title' => 'Read Today\'s News',
        'detail' => $todayNews > 0 ? $todayNews . ' Day ' . $currentDay . ' article' . ($todayNews === 1 ? '' : 's') . ' released' : 'No Day ' . $currentDay . ' articles are scheduled',
        'state' => taskState(hasStudentTaskEvent($pdo, $userId, 'news_viewed', $currentDay), $todayNews > 0),
        'url' => appUrl('public/news.php'),
        'action' => 'Open News',
    ],
    [
        'title' => 'Check Live Map',
        'detail' => $releasedIncidents > 0 ? $releasedIncidents . ' released map incident' . ($releasedIncidents === 1 ? '' : 's') : 'No map incidents have been released yet',
        'state' => taskState(hasStudentTaskEvent($pdo, $userId, 'map_viewed', $currentDay), $releasedIncidents > 0),
        'url' => appUrl('public/map_live.php'),
        'action' => 'Open Map',
    ],
    [
        'title' => 'Post To Chat',
        'detail' => $chatToday > 0 ? $chatToday . ' chat post' . ($chatToday === 1 ? '' : 's') . ' today' : 'Post in the general or sector channel when you have an update',
        'state' => taskState($chatToday > 0),
        'url' => appUrl('public/chat.php'),
        'action' => 'Open Chat',
    ],
    [
        'title' => 'Respond To Red Team Feedback',
        'detail' => $revisionReports > 0 ? $revisionReports . ' report' . ($revisionReports === 1 ? '' : 's') . ' need revision' : 'No revision requests are waiting',
        'state' => taskState($revisionReports === 0),
        'url' => appUrl('public/my_reports.php'),
        'action' => 'My Reports',
    ],

];

if ($currentState === 'active') {
    $tasks[] = [
        'title' => 'Day ' . $currentDay . ' Reflection',
        'detail' => $dailyReflection ? 'Today’s reflection is complete.' : dailyReflectionPrompt(),
        'state' => taskState($dailyReflection !== null),
        'url' => appUrl('public/reflection.php?day=' . $currentDay),
        'action' => $dailyReflection ? 'View Reflection' : 'Write Reflection',
    ];
    if ($currentDay === 5) {
        $tasks[] = [
            'title' => 'After Action Report (AAR)',
            'detail' => 'Provide a detailed assessment of your work throughout the simulation, teamwork, learning, and suggestions for future simulations.',
            'state' => taskState($aarCount > 0),
            'url' => $aarCount > 0 ? appUrl('public/my_reports.php') : appUrl('public/submit_report.php?aar=1' . ($aarDeadline ? '&deadline_id=' . (int)$aarDeadline['id'] : '')),
            'action' => $aarCount > 0 ? 'View Report' : 'Write AAR',
        ];
    }
}

$completedRequired = 0;
$requiredTotal = 0;
foreach ($tasks as $task) {
    if ($task['state']['label'] === 'Not Required') {
        continue;
    }
    $requiredTotal++;
    if ($task['state']['label'] === 'Complete') {
        $completedRequired++;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Student Task Checklist</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Student Task Checklist</h1>
      <p><?= htmlspecialchars(simulationStateLabel($currentState)) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="dashboard-grid control-overview-grid">
      <article class="metric-card"><span>Required Tasks</span><strong><?= (int)$completedRequired ?> / <?= (int)$requiredTotal ?></strong><small>completed automatically where possible</small></article>
      <article class="metric-card"><span>Revision Requests</span><strong><?= (int)$revisionReports ?></strong><small>returned by red team/admin</small></article>
      <article class="metric-card"><span>Day <?= (int)$currentDay ?> Reflection</span><strong><?= $dailyReflection ? 'Complete' : 'Pending' ?></strong><small>one reflection per simulation day</small></article>
    </section>

    <section class="task-checklist">
      <?php foreach ($tasks as $task): ?>
        <article class="card task-card">
          <div>
            <div class="panel-heading">
              <h2><?= htmlspecialchars($task['title']) ?></h2>
              <span class="status-badge <?= htmlspecialchars($task['state']['class']) ?>"><?= htmlspecialchars($task['state']['label']) ?></span>
            </div>
            <p><?= htmlspecialchars($task['detail']) ?></p>
          </div>
          <a class="button-link" href="<?= htmlspecialchars($task['url']) ?>"><?= htmlspecialchars($task['action']) ?></a>
        </article>
      <?php endforeach; ?>
    </section>
  </main>
</body>
</html>
