<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$userRole = $user['role'];
$viewRole = $userRole;
if ($userRole === 'admin' && in_array(($_GET['view'] ?? ''), ['student', 'red_team'], true)) {
    $viewRole = $_GET['view'];
}
$currentDay = getCurrentSimulationDay($pdo);
$currentState = getSimulationState($pdo);
$studentEngagementEnabled = studentEngagementDashboardEnabled($pdo);
$studentRankEnabled = studentEngagementRankEnabled($pdo);
$userChatChannel = userSectorChannel($pdo, $user);
$userChatUrl = appUrl('public/chat.php?channel=' . urlencode($userChatChannel));
$dashboardRequestedChatChannel = $_GET['chat_channel'] ?? (($userRole === 'student') ? $userChatChannel : 'all');
$dashboardChatChannel = array_key_exists($dashboardRequestedChatChannel, CHAT_CHANNELS) && canAccessChatChannelForUser($pdo, $user, $dashboardRequestedChatChannel) ? $dashboardRequestedChatChannel : 'all';
$dashboardChatChannels = array_filter(CHAT_CHANNELS, static function ($label, $key) use ($pdo, $user) {
    return canAccessChatChannelForUser($pdo, $user, $key);
}, ARRAY_FILTER_USE_BOTH);
$userPositionLabel = (($user['role'] ?? '') === 'admin' && trim((string)($user['position'] ?? '')) === '')
    ? 'Administrator'
    : (trim((string)($user['position'] ?? '')) ?: 'Participant');

function dashboardCount(PDO $pdo, string $sql): int {
    $stmt = $pdo->query($sql);
    return (int)$stmt->fetchColumn();
}

function dashboardRows(PDO $pdo, string $sql): array {
    $stmt = $pdo->query($sql);
    return $stmt->fetchAll();
}

function dashboardChatMessages(PDO $pdo, string $channel): array {
    $stmt = $pdo->prepare('SELECT sender_name, message, channel, created_at FROM chat_messages WHERE channel = ? ORDER BY created_at DESC LIMIT 4');
    $stmt->execute([$channel]);
    return $stmt->fetchAll();
}

function dashboardReleasedNewsCount(PDO $pdo, int $currentDay): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM news_items WHERE release_day <= ?');
    $stmt->execute([$currentDay]);
    return (int)$stmt->fetchColumn();
}

function dashboardReleasedNews(PDO $pdo, int $currentDay): array {
    $stmt = $pdo->prepare('SELECT id, headline, body, release_day, source_date, published_at FROM news_items WHERE release_day <= ? ORDER BY release_day DESC, COALESCE(source_date, DATE(published_at)) DESC, published_at DESC LIMIT 20');
    $stmt->execute([$currentDay]);
    return $stmt->fetchAll();
}

function dashboardUserNotifications(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY is_read ASC, created_at DESC LIMIT 5');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function dashboardUnreadNotificationCount(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function dashboardMyReports(PDO $pdo, array $user): array {
    $stmt = $pdo->prepare('SELECT reports.*, (SELECT COUNT(*) FROM report_feedback WHERE report_id = reports.id) AS feedback_count FROM reports WHERE user_id = ? OR (user_id IS NULL AND submitted_by_name = ?) ORDER BY created_at DESC LIMIT 4');
    $stmt->execute([$user['id'], $user['full_name']]);
    return $stmt->fetchAll();
}

function dashboardUserPointTotal(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(points), 0) FROM point_events WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function dashboardUserPointEvents(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare('SELECT event_type, points, created_at FROM point_events WHERE user_id = ? ORDER BY created_at DESC LIMIT 6');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function dashboardUserPointCategories(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare('SELECT event_type, COALESCE(SUM(points), 0) AS total_points, COUNT(*) AS event_count FROM point_events WHERE user_id = ? GROUP BY event_type ORDER BY total_points DESC, event_type ASC');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function dashboardUserEngagementRank(PDO $pdo, int $userId): ?array {
    $stmt = $pdo->query("SELECT users.id, COALESCE(SUM(point_events.points), 0) AS total_points FROM users LEFT JOIN point_events ON point_events.user_id = users.id WHERE users.role = 'student' AND users.is_suspended = 0 GROUP BY users.id ORDER BY total_points DESC, users.full_name ASC");
    $rows = $stmt->fetchAll();
    $total = count($rows);
    foreach ($rows as $index => $row) {
        if ((int)$row['id'] === $userId) {
            return [
                'rank' => $index + 1,
                'total' => $total,
                'points' => (int)$row['total_points'],
            ];
        }
    }

    return null;
}

function dashboardReviewQueue(PDO $pdo): array {
    $stmt = $pdo->query("SELECT reports.*, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name FROM reports LEFT JOIN users ON users.id = reports.user_id WHERE reports.status IN ('submitted', 'under_review', 'needs_revision') ORDER BY CASE reports.status WHEN 'submitted' THEN 1 WHEN 'under_review' THEN 2 WHEN 'needs_revision' THEN 3 ELSE 4 END, reports.created_at ASC LIMIT 6");
    return $stmt->fetchAll();
}

function dashboardStudentRevisionReports(PDO $pdo, array $user): array {
    $stmt = $pdo->prepare("SELECT id, title, status, deadline_label, report_day, updated_at, created_at FROM reports WHERE status = 'needs_revision' AND (user_id = ? OR (user_id IS NULL AND submitted_by_name = ?)) ORDER BY COALESCE(updated_at, created_at) DESC LIMIT 5");
    $stmt->execute([(int)$user['id'], $user['full_name']]);
    return $stmt->fetchAll();
}

function dashboardUnreadTodayNews(PDO $pdo, int $currentDay, array $user): array {
    $stmt = $pdo->prepare('SELECT ni.id, ni.headline, ni.body, ni.release_day, ni.source_date, ni.published_at FROM news_items ni LEFT JOIN news_reads nr ON nr.news_item_id = ni.id AND nr.user_id = ? WHERE ni.release_day = ? AND nr.news_item_id IS NULL ORDER BY COALESCE(ni.source_date, DATE(ni.published_at)) DESC, ni.published_at DESC');
    $stmt->execute([(int)$user['id'], $currentDay]);
    return $stmt->fetchAll();
}

function dashboardUnreadTodayIncidents(PDO $pdo, int $currentDay, array $user): array {
  $stmt = $pdo->prepare('SELECT mi.id, mi.title, mi.description, mi.location, mi.release_day, mi.created_at FROM map_injects mi LEFT JOIN incident_reads ir ON ir.inject_id = mi.id AND ir.user_id = ? WHERE mi.release_day = ? AND mi.is_cleared = 0 AND ir.inject_id IS NULL AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized")) ORDER BY mi.created_at DESC');
    $stmt->execute([(int)$user['id'], $currentDay]);
    return $stmt->fetchAll();
}

function dashboardIncidentsNeedingResponse(PDO $pdo, int $currentDay): array {
  $stmt = $pdo->prepare('SELECT mi.id, mi.title, mi.description, mi.location, mi.release_day, mi.created_at FROM map_injects mi WHERE mi.release_day <= ? AND mi.is_cleared = 0 AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized")) AND NOT EXISTS (SELECT 1 FROM reports r WHERE r.status <> "draft" AND r.report_day >= mi.release_day AND r.created_at >= mi.created_at AND NOT EXISTS (SELECT 1 FROM report_inject_links ril2 WHERE ril2.report_id = r.id)) ORDER BY mi.release_day ASC, mi.created_at ASC LIMIT 6');
    $stmt->execute([$currentDay]);
    return $stmt->fetchAll();
}

function dashboardActiveChannels(PDO $pdo): array {
    $stmt = $pdo->query('SELECT channel, COUNT(*) AS total, MAX(created_at) AS last_message_at FROM chat_messages WHERE created_at >= DATE_SUB(NOW(), INTERVAL 60 MINUTE) GROUP BY channel ORDER BY last_message_at DESC LIMIT 6');
    return $stmt->fetchAll();
}

function dashboardUnreadPrivateMessageCount(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM private_messages WHERE recipient_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function dashboardInactiveStudentCount(PDO $pdo, int $inactiveHours): int {
    $inactiveHours = max(1, min(168, $inactiveHours));
    $stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student' AND is_suspended = 0 AND (last_seen_at IS NULL OR last_seen_at < DATE_SUB(NOW(), INTERVAL {$inactiveHours} HOUR))");
    return (int)$stmt->fetchColumn();
}

function dashboardMissingNewsForDay(PDO $pdo, int $day): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM news_items WHERE release_day = ?');
    $stmt->execute([$day]);
    return (int)$stmt->fetchColumn() === 0;
}

function dashboardDeadlinesComingDue(PDO $pdo, int $currentDay): int {
    $endDay = min(5, $currentDay + 1);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM submission_deadlines WHERE is_active = 1 AND due_day BETWEEN ? AND ?');
    $stmt->execute([$currentDay, $endDay]);
    return (int)$stmt->fetchColumn();
}

function dashboardPriorityItems(array $counts, int $inactiveStudents, int $unansweredIncidents, bool $missingDayThreeNews, int $deadlinesComingDue, int $inactiveHours, string $viewRole): array {
    $items = [
        [
            'label' => 'Reports needing review',
            'count' => $counts['submitted_reports'] + $counts['under_review_reports'],
            'detail' => $counts['submitted_reports'] . ' submitted · ' . $counts['under_review_reports'] . ' in review',
            'url' => appUrl('public/red_team_queue.php'),
            'roles' => ['admin', 'red_team'],
        ],
        [
            'label' => 'Reports needing revision',
            'count' => $counts['needs_revision_reports'],
            'detail' => 'Returned to students',
            'url' => appUrl('public/red_team_queue.php'),
            'roles' => ['admin', 'red_team'],
        ],
        [
            'label' => 'Students inactive',
            'count' => $inactiveStudents,
            'detail' => 'No activity in ' . $inactiveHours . ' hours',
            'url' => appUrl('public/presence.php'),
            'roles' => ['admin'],
        ],
        [
            'label' => 'Unanswered incidents',
            'count' => $unansweredIncidents,
            'detail' => 'Released incidents without a later report response',
            'url' => appUrl('public/map_live.php'),
            'roles' => ['admin', 'red_team'],
        ],
        [
            'label' => 'Missing Day 3 news',
            'count' => $missingDayThreeNews ? 1 : 0,
            'detail' => $missingDayThreeNews ? 'No articles scheduled for Day 3' : 'Day 3 has scheduled news',
            'url' => appUrl('public/post_news.php'),
            'roles' => ['admin'],
        ],
        [
            'label' => 'Deadlines coming due',
            'count' => $deadlinesComingDue,
            'detail' => 'Due today or next simulation day',
            'url' => appUrl('public/report_deadlines.php'),
            'roles' => ['admin'],
        ],
    ];

    return array_values(array_filter($items, static function ($item) use ($viewRole) {
        return in_array($viewRole, $item['roles'], true);
    }));
}

function dashboardExcerpt(?string $text, int $limit = 120): string {
    $text = trim((string)$text);
    if (strlen($text) <= $limit) {
        return $text;
    }

    return rtrim(substr($text, 0, $limit - 3)) . '...';
}

function renderDashboardChatFeed(array $messages): void {
    if (!$messages) {
        echo '<p class="empty-state">No messages yet.</p>';
        return;
    }

    foreach ($messages as $chat) {
        echo '<div class="feed-item">';
        echo '<strong>' . htmlspecialchars($chat['sender_name']) . '</strong>';
        echo '<p>' . htmlspecialchars(dashboardExcerpt($chat['message'])) . '</p>';
        echo '<small>' . htmlspecialchars(CHAT_CHANNELS[$chat['channel']] ?? $chat['channel']) . ' · ' . htmlspecialchars($chat['created_at']) . '</small>';
        echo '</div>';
    }
}

$latestMessages = dashboardChatMessages($pdo, $dashboardChatChannel);
if (($_GET['ajax'] ?? '') === 'dashboard_chat') {
    header('Content-Type: text/html; charset=utf-8');
    renderDashboardChatFeed($latestMessages);
    exit;
}

$counts = [
    'reports' => dashboardCount($pdo, 'SELECT COUNT(*) FROM reports'),
    'draft_reports' => dashboardCount($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'draft'"),
    'submitted_reports' => dashboardCount($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'submitted'"),
    'under_review_reports' => dashboardCount($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'under_review'"),
    'needs_revision_reports' => dashboardCount($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'needs_revision'"),
    'accepted_reports' => dashboardCount($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'accepted'"),
    'rejected_reports' => dashboardCount($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'rejected'"),
    'finalized_reports' => dashboardCount($pdo, "SELECT COUNT(*) FROM reports WHERE status = 'finalized'"),
    'messages' => dashboardCount($pdo, 'SELECT COUNT(*) FROM chat_messages'),
    'injects' => dashboardCount($pdo, 'SELECT COUNT(*) FROM map_injects mi WHERE mi.release_day <= ' . (int)$currentDay . ' AND mi.is_cleared = 0 AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized"))'),
    'events' => dashboardCount($pdo, 'SELECT COUNT(*) FROM timeline_events'),
    'participants' => dashboardCount($pdo, 'SELECT COUNT(*) FROM users WHERE is_suspended = 0'),
    'active_users' => dashboardCount($pdo, 'SELECT COUNT(*) FROM users WHERE is_suspended = 0 AND last_seen_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)'),
    'released_news' => dashboardReleasedNewsCount($pdo, $currentDay),
    'activity' => dashboardCount($pdo, 'SELECT COUNT(*) FROM activity_events'),
    'unread_notifications' => dashboardUnreadNotificationCount($pdo, (int)$user['id']),
    'queued_news' => dashboardCount($pdo, 'SELECT COUNT(*) FROM news_items WHERE release_day > ' . (int)$currentDay),
];

$latestReports = dashboardRows($pdo, 'SELECT reports.*, COALESCE(reports.submitted_by_name, users.full_name) AS submitter_name FROM reports LEFT JOIN users ON users.id = reports.user_id ORDER BY reports.created_at DESC LIMIT 4');
$latestNews = dashboardReleasedNews($pdo, $currentDay);
$liveInjectFilter = ' WHERE mi.release_day <= ' . (int)$currentDay . ' AND mi.is_cleared = 0 AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized"))';
$latestIncidents = dashboardRows($pdo, 'SELECT mi.id, mi.title, mi.description, mi.location, mi.latitude, mi.longitude, mi.release_day, mi.image_path, mi.created_at FROM map_injects mi' . $liveInjectFilter . ' ORDER BY mi.release_day DESC, mi.created_at DESC');
$dashboardMapIncidents = dashboardRows($pdo, 'SELECT mi.id, mi.title, mi.description, mi.location, mi.latitude, mi.longitude, mi.release_day, mi.image_path FROM map_injects mi' . $liveInjectFilter . ' ORDER BY mi.release_day DESC, mi.created_at DESC');
$dashboardUnlocatedCount = count(array_filter($dashboardMapIncidents, static fn($inject) => !injectHasMapLocation($inject)));
$dashboardMapPoints = array_values(array_map(static function ($inject) {
    [$lat, $lng] = normalizeCoordinatePair($inject['latitude'] ?? null, $inject['longitude'] ?? null);
    return [
      'id' => (int)$inject['id'],
        'title' => $inject['title'],
        'description' => $inject['description'],
        'location' => $inject['location'],
        'releaseDay' => (int)$inject['release_day'],
        'imageUrl' => !empty($inject['image_path']) ? appResourceUrl($inject['image_path']) : null,
        'lat' => $lat,
        'lng' => $lng,
    ];
}, $dashboardMapIncidents));
$latestEvents = dashboardRows($pdo, 'SELECT title, description, created_at FROM timeline_events ORDER BY created_at DESC LIMIT 20');
$participants = dashboardRows($pdo, 'SELECT id, full_name, role, position FROM users WHERE is_suspended = 0 ORDER BY created_at DESC LIMIT 5');
$activityEvents = dashboardRows($pdo, 'SELECT * FROM activity_events ORDER BY created_at DESC LIMIT 20');
$latestNotifications = dashboardUserNotifications($pdo, (int)$user['id']);
$myReports = dashboardMyReports($pdo, $user);
$reviewQueue = dashboardReviewQueue($pdo);
$dailyReflection = in_array($userRole, ['student', 'red_team'], true) ? dailyReflectionForDay($pdo, (int)$user['id'], $currentDay) : null;
$showDailyReflection = $currentState === 'active';
$aarDeadline = afterActionReportDeadline($pdo);
$showAar = $currentState === 'active' && $currentDay === 5;
$aarUrl = appUrl('public/submit_report.php?aar=1' . ($aarDeadline ? '&deadline_id=' . (int)$aarDeadline['id'] : ''));
$aarSubmitted = false;
if (in_array($userRole, ['student', 'red_team'], true)) {
    $aarStmt = $pdo->prepare("SELECT COUNT(*) FROM reports WHERE user_id = ? AND report_type = 'aar' AND status <> 'draft'");
    $aarStmt->execute([(int)$user['id']]);
    $aarSubmitted = (int)$aarStmt->fetchColumn() > 0;
}
$studentRevisionReports = $userRole === 'student' ? dashboardStudentRevisionReports($pdo, $user) : [];
$todayNews = dashboardUnreadTodayNews($pdo, $currentDay, $user);
$todayIncidents = dashboardUnreadTodayIncidents($pdo, $currentDay, $user);
$injectsNeedingResponse = dashboardIncidentsNeedingResponse($pdo, $currentDay);
$activeChannels = dashboardActiveChannels($pdo);
$unreadPrivateMessages = dashboardUnreadPrivateMessageCount($pdo, (int)$user['id']);
$inactiveHours = 24;
$inactiveStudents = dashboardInactiveStudentCount($pdo, $inactiveHours);
$missingDayThreeNews = dashboardMissingNewsForDay($pdo, 3);
$deadlinesComingDue = dashboardDeadlinesComingDue($pdo, $currentDay);
$priorityItems = dashboardPriorityItems($counts, $inactiveStudents, count($injectsNeedingResponse), $missingDayThreeNews, $deadlinesComingDue, $inactiveHours, $viewRole);
$studentPointTotal = ($userRole === 'student' && $studentEngagementEnabled) ? dashboardUserPointTotal($pdo, (int)$user['id']) : 0;
$studentPointEvents = ($userRole === 'student' && $studentEngagementEnabled) ? dashboardUserPointEvents($pdo, (int)$user['id']) : [];
$studentPointCategories = ($userRole === 'student' && $studentEngagementEnabled) ? dashboardUserPointCategories($pdo, (int)$user['id']) : [];
$studentEngagementRank = ($userRole === 'student' && $studentEngagementEnabled && $studentRankEnabled) ? dashboardUserEngagementRank($pdo, (int)$user['id']) : null;

$roleCopy = [
    'student' => 'Track your submissions, monitor feedback, follow released scenario content, and coordinate with the room.',
    'red_team' => 'Keep the review queue moving, add feedback, and monitor how participants respond to scenario pressure.',
    'admin' => 'Run the control cell: advance the scenario day, manage scheduled content, publish injects, and monitor platform activity.',
];

$primaryActions = [
    'student' => [
        ['label' => 'Dashboard', 'url' => appUrl(), 'kind' => 'primary'],
        ['label' => 'Status Board', 'url' => appUrl('public/status_board.php'), 'kind' => 'primary'],
        ['label' => 'Submit Report', 'url' => appUrl('public/submit_report.php'), 'kind' => 'primary'],
        ['label' => 'Task Checklist', 'url' => appUrl('public/student_tasks.php'), 'kind' => 'primary'],
        ['label' => 'My Reports', 'url' => appUrl('public/my_reports.php'), 'kind' => 'primary'],
        ['label' => 'Personnel Directory', 'url' => appUrl('public/role_directory.php'), 'kind' => 'primary'],
        ['label' => 'Open Chat', 'url' => $userChatUrl, 'kind' => 'primary'],
        ['label' => 'Live Map', 'url' => appUrl('public/map_live.php'), 'kind' => 'primary'],
        ['label' => 'Scenario Briefing', 'url' => appUrl('public/briefing.php'), 'kind' => 'secondary'],
        ['label' => 'Scenario News', 'url' => appUrl('public/news.php'), 'kind' => 'secondary'],
        ['label' => 'Timeline', 'url' => appUrl('public/timeline.php'), 'kind' => 'secondary'],
        ['label' => 'Profile', 'url' => appUrl('public/profile.php'), 'kind' => 'secondary'],
    ],
    'red_team' => [
        ['label' => 'Dashboard', 'url' => appUrl(), 'kind' => 'primary'],
        ['label' => 'Status Board', 'url' => appUrl('public/status_board.php'), 'kind' => 'primary'],
        ['label' => 'Red Team Queue', 'url' => appUrl('public/red_team_queue.php'), 'kind' => 'primary'],
        ['label' => 'Activity Feed', 'url' => appUrl('public/activity.php'), 'kind' => 'primary'],
        ['label' => 'Live Map', 'url' => appUrl('public/map_live.php'), 'kind' => 'primary'],
        ['label' => 'Manage Incidents', 'url' => appUrl('public/post_inject.php'), 'kind' => 'secondary'],
        ['label' => 'Red Team Chat', 'url' => appUrl('public/chat.php?channel=red_team_ops'), 'kind' => 'secondary'],
        ['label' => 'Roster', 'url' => appUrl('public/roster.php'), 'kind' => 'secondary'],
        ['label' => 'Scenario News', 'url' => appUrl('public/news.php'), 'kind' => 'secondary'],
        ['label' => 'Timeline', 'url' => appUrl('public/timeline.php'), 'kind' => 'secondary'],
        ['label' => 'Profile', 'url' => appUrl('public/profile.php'), 'kind' => 'secondary'],
    ],
    'admin' => [
        ['label' => 'Dashboard', 'url' => appUrl(), 'kind' => 'primary'],
        ['label' => 'Status Board', 'url' => appUrl('public/status_board.php'), 'kind' => 'primary'],
        ['label' => 'Setup Wizard', 'url' => appUrl('public/setup_wizard.php'), 'kind' => 'primary'],
        ['label' => 'Control Center', 'url' => appUrl('public/simulation_control.php'), 'kind' => 'primary'],
        ['label' => 'Manage Map Incidents', 'url' => appUrl('public/post_inject.php'), 'kind' => 'primary'],
        ['label' => 'Instructor Alerts', 'url' => appUrl('public/instructor_alerts.php'), 'kind' => 'primary'],
        ['label' => 'Review Queue', 'url' => appUrl('public/red_team_queue.php'), 'kind' => 'primary'],
        ['label' => 'Gradebook', 'url' => appUrl('public/gradebook.php'), 'kind' => 'primary'],
        ['label' => 'Personnel Directory', 'url' => appUrl('public/role_directory.php'), 'kind' => 'primary'],
        ['label' => 'Timeline Event', 'url' => appUrl('public/post_timeline.php'), 'kind' => 'primary'],
        ['label' => 'Archive Snapshots', 'url' => appUrl('public/archive_snapshots.php'), 'kind' => 'secondary'],
        ['label' => 'Demo Seed', 'url' => appUrl('public/demo_seed.php'), 'kind' => 'secondary'],
        ['label' => 'System Health', 'url' => appUrl('public/system_health.php'), 'kind' => 'secondary'],
        ['label' => 'Permission Audit', 'url' => appUrl('public/permission_audit.php'), 'kind' => 'secondary'],
        ['label' => 'Debrief Export', 'url' => appUrl('public/debrief_export.php'), 'kind' => 'secondary'],
        ['label' => 'Manage Roles', 'url' => appUrl('public/manage_roles.php'), 'kind' => 'secondary'],
        ['label' => 'Admin Console', 'url' => appUrl('public/admin.php'), 'kind' => 'secondary'],
        ['label' => 'Profile', 'url' => appUrl('public/profile.php'), 'kind' => 'secondary'],
    ],
];

if (!isset($primaryActions[$viewRole])) {
    $primaryActions[$viewRole] = $primaryActions['student'];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Simulation Dashboard</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Simulation Dashboard</h1>
      <p><?= htmlspecialchars($userPositionLabel) ?> · <?= htmlspecialchars($auth->getRoles()[$user['role']] ?? $user['role']) ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>

  <main class="container dashboard-shell">
    <section class="dashboard-hero">
      <div>
        <span class="dashboard-eyebrow">Integrated Security Simulation</span>
        <h2>Welcome, <?= htmlspecialchars($user['full_name']) ?></h2>
        <p><?= htmlspecialchars($roleCopy[$viewRole] ?? $roleCopy['student']) ?></p>
      </div>
      <div class="dashboard-identity">
        <strong><?= htmlspecialchars($userPositionLabel) ?></strong>
        <span><?= htmlspecialchars($auth->getRoles()[$user['role']] ?? $user['role']) ?><?= $viewRole !== $userRole ? ' viewing as ' . htmlspecialchars($auth->getRoles()[$viewRole] ?? ucwords(str_replace('_', ' ', $viewRole))) : '' ?></span>
        <span class="state-pill state-<?= htmlspecialchars($currentState) ?>"><?= htmlspecialchars(simulationStateLabel($currentState)) ?></span>
      </div>
    </section>

    <?php if ($userRole === 'admin'): ?>
      <section class="view-toggle" aria-label="Dashboard view">
        <a class="<?= $viewRole === 'admin' ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl()) ?>">Admin View</a>
        <a class="<?= $viewRole === 'student' ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('?view=student')) ?>">Student View</a>
        <a class="<?= $viewRole === 'red_team' ? 'active' : '' ?>" href="<?= htmlspecialchars(appUrl('?view=red_team')) ?>">Red Team View</a>
      </section>
    <?php endif; ?>

    <section class="dashboard-actions" aria-label="Primary actions">
      <?php foreach ($primaryActions[$viewRole] as $action): ?>
        <a class="action-tile <?= $action['kind'] === 'primary' ? 'action-primary' : '' ?>" href="<?= htmlspecialchars($action['url']) ?>">
          <?= htmlspecialchars($action['label']) ?>
        </a>
      <?php endforeach; ?>
    </section>

    <?php if (in_array($viewRole, ['admin', 'red_team'], true)): ?>
      <section class="dashboard-panel priority-panel">
        <div class="panel-heading">
          <h3>What Needs Attention?</h3>
          <a href="<?= htmlspecialchars(appUrl('public/activity.php')) ?>">Activity</a>
        </div>
        <div class="priority-list">
          <?php foreach ($priorityItems as $item): ?>
            <a class="priority-item <?= (int)$item['count'] > 0 ? 'priority-active' : 'priority-clear' ?>" href="<?= htmlspecialchars($item['url']) ?>">
              <span>
                <strong><?= htmlspecialchars($item['label']) ?></strong>
                <small><?= htmlspecialchars($item['detail']) ?></small>
              </span>
              <b><?= (int)$item['count'] ?></b>
            </a>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>

    <?php if ($viewRole === 'student'): ?>
      <section class="role-dashboard">
        <article class="dashboard-panel panel-wide">
          <div class="panel-heading">
            <h3>Student Task Queue</h3>
            <a href="<?= htmlspecialchars(appUrl('public/student_tasks.php')) ?>">Full checklist</a>
          </div>
          <div class="control-grid">
            <div>
              <span>Reports Needing Revision</span>
              <strong><?= count($studentRevisionReports) ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/my_reports.php')) ?>">Review feedback</a>
            </div>
            <div>
              <span>Day <?= (int)$currentDay ?> Reflection</span>
              <strong><?= $dailyReflection ? 'Complete' : ($showDailyReflection ? 'Due today' : 'Closed') ?></strong>
              <?php if ($showDailyReflection): ?><a href="<?= htmlspecialchars(appUrl('public/reflection.php?day=' . $currentDay)) ?>"><?= $dailyReflection ? 'View reflection' : 'Write reflection' ?></a><?php endif; ?>
            </div>
            <div>
              <span>Unread News</span>
              <strong><?= count($todayNews) ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/news.php')) ?>">Read news</a>
            </div>
            <div>
              <span>Unreviewed Incidents</span>
              <strong><?= count($todayIncidents) ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">Open map</a>
            </div>
          </div>
        </article>
        <article class="dashboard-panel panel-wide">
          <div class="panel-heading">
            <h3>What Needs Attention</h3>
          </div>
          <div class="feed-list dashboard-scroll-feed">
            <?php if (!$studentRevisionReports && !$showDailyReflection && !$showAar && !$todayNews && !$todayIncidents): ?><p class="empty-state">No urgent student tasks right now.</p><?php endif; ?>
            <?php foreach ($studentRevisionReports as $report): ?>
              <div class="feed-item">
                <strong><?= htmlspecialchars($report['title']) ?></strong>
                <p>Red team requested revision.</p>
                <small><?= htmlspecialchars($report['deadline_label'] ?: 'No deadline selected') ?></small>
                <a href="<?= htmlspecialchars(appUrl('public/edit_report.php?id=' . (int)$report['id'])) ?>">Edit report</a>
              </div>
            <?php endforeach; ?>
            <?php if ($showDailyReflection): ?>
              <div class="feed-item">
                <strong>Day <?= (int)$currentDay ?> Reflection · <?= $dailyReflection ? 'Complete' : 'Due today' ?></strong>
                <?php if (!$dailyReflection): ?><p><?= htmlspecialchars(dailyReflectionPrompt()) ?></p><?php endif; ?>
                <a href="<?= htmlspecialchars(appUrl('public/reflection.php?day=' . $currentDay)) ?>"><?= $dailyReflection ? 'View or update reflection' : 'Write reflection' ?></a>
              </div>
            <?php endif; ?>
            <?php if ($showAar): ?>
              <div class="feed-item">
                <strong>After Action Report (AAR) · <?= $aarSubmitted ? 'Submitted' : 'Due today' ?></strong>
                <p>Provide a detailed assessment of your work throughout the simulation, your teamwork, your response to issues, what you learned, and suggestions for future simulations.</p>
                <a href="<?= htmlspecialchars($aarSubmitted ? appUrl('public/my_reports.php') : $aarUrl) ?>"><?= $aarSubmitted ? 'View report' : 'Write After Action Report (AAR)' ?></a>
              </div>
            <?php endif; ?>
            <?php foreach ($todayNews as $item): ?>
              <div class="feed-item">
                <strong><?= htmlspecialchars($item['headline']) ?></strong>
                <p><?= htmlspecialchars(dashboardExcerpt($item['body'])) ?></p>
                <a href="<?= htmlspecialchars(appUrl('public/news_article.php?id=' . (int)$item['id'])) ?>">Read article</a>
              </div>
            <?php endforeach; ?>
            <?php foreach ($todayIncidents as $inject): ?>
              <div class="feed-item">
                <strong><?= htmlspecialchars($inject['title']) ?></strong>
                <p><?= htmlspecialchars(dashboardExcerpt($inject['description'])) ?></p>
                <small><?= htmlspecialchars($inject['location']) ?></small>
                <a href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">View map</a>
              </div>
            <?php endforeach; ?>
          </div>
        </article>
        <?php if ($userRole === 'student' && $studentEngagementEnabled): ?>
          <article class="dashboard-panel panel-wide">
            <div class="panel-heading">
              <h3>My Engagement</h3>
              <a href="<?= htmlspecialchars(appUrl('public/points.php')) ?>">How points work</a>
            </div>
            <div class="engagement-summary-grid">
              <div>
                <span>Total Points</span>
                <strong><?= (int)$studentPointTotal ?></strong>
              </div>
              <?php if ($studentEngagementRank): ?>
                <div>
                  <span>Class Rank</span>
                  <strong><?= (int)$studentEngagementRank['rank'] ?> / <?= (int)$studentEngagementRank['total'] ?></strong>
                </div>
              <?php endif; ?>
            </div>
            <div class="dashboard-grid compact-dashboard-grid">
              <div class="feed-list dashboard-scroll-feed">
                <h4>Engagement by Category</h4>
                <?php if (!$studentPointCategories): ?><p class="empty-state">No point activity yet.</p><?php endif; ?>
                <?php foreach ($studentPointCategories as $category): ?>
                  <div class="feed-item">
                    <strong><?= htmlspecialchars(pointEventLabel($category['event_type'])) ?></strong>
                    <p><?= (int)$category['total_points'] ?> point<?= (int)$category['total_points'] === 1 ? '' : 's' ?></p>
                    <small><?= (int)$category['event_count'] ?> event<?= (int)$category['event_count'] === 1 ? '' : 's' ?></small>
                  </div>
                <?php endforeach; ?>
              </div>
              <div class="feed-list dashboard-scroll-feed">
                <h4>Recent Point Events</h4>
                <?php if (!$studentPointEvents): ?><p class="empty-state">No recent point events yet.</p><?php endif; ?>
                <?php foreach ($studentPointEvents as $event): ?>
                  <div class="feed-item">
                    <strong><?= htmlspecialchars(pointEventLabel($event['event_type'])) ?></strong>
                    <p><?= (int)$event['points'] ?> point<?= (int)$event['points'] === 1 ? '' : 's' ?></p>
                    <small><?= htmlspecialchars($event['created_at']) ?></small>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          </article>
        <?php endif; ?>
        <article class="dashboard-panel panel-wide">
          <div class="panel-heading">
            <h3>My Report Queue</h3>
            <a href="<?= htmlspecialchars(appUrl('public/my_reports.php')) ?>">View all</a>
          </div>
          <div class="feed-list dashboard-scroll-feed">
            <?php if (!$myReports): ?><p class="empty-state">You have not submitted a report yet.</p><?php endif; ?>
            <?php foreach ($myReports as $report): ?>
              <div class="feed-item">
                <strong><?= htmlspecialchars($report['title']) ?></strong>
                <p><?= htmlspecialchars(dashboardExcerpt(plainReportText($report['body']))) ?></p>
                <small>
                  <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span>
                  · <?= (int)$report['feedback_count'] ?> feedback item<?= (int)$report['feedback_count'] === 1 ? '' : 's' ?>
                  <?= !empty($report['submitter_sector']) ? ' · ' . htmlspecialchars($report['submitter_sector']) : '' ?>
                </small>
                <?php if (!empty($report['collaborated_roles'])): ?><small>Collaborated with: <?= htmlspecialchars(dashboardExcerpt($report['collaborated_roles'], 90)) ?></small><?php endif; ?>
                <a href="<?= htmlspecialchars(appUrl('public/edit_report.php?id=' . (int)$report['id'])) ?>">Edit report</a>
              </div>
            <?php endforeach; ?>
          </div>
        </article>
      </section>
    <?php elseif ($viewRole === 'red_team'): ?>
      <section class="role-dashboard">
        <?php if ($userRole === 'red_team'): ?>
          <article class="dashboard-panel panel-wide red-team-submissions">
            <div class="panel-heading"><h3>Your Submissions</h3><a href="<?= htmlspecialchars(appUrl('public/my_reports.php')) ?>">My reports</a></div>
            <p class="form-note">Red team members submit the daily reflection and the final After Action Report too.</p>
            <div class="control-grid">
              <div>
                <span>Day <?= (int)$currentDay ?> Reflection</span>
                <strong><?= $dailyReflection ? 'Complete' : ($showDailyReflection ? 'Due today' : 'Closed') ?></strong>
                <?php if ($showDailyReflection): ?><a href="<?= htmlspecialchars(appUrl('public/reflection.php')) ?>"><?= $dailyReflection ? 'View reflection' : 'Write reflection' ?></a><?php endif; ?>
              </div>
              <div>
                <span>After Action Report (AAR)</span>
                <strong><?= $aarSubmitted ? 'Submitted' : ($showAar ? 'Due today' : 'Opens on Day 5') ?></strong>
                <?php if ($aarSubmitted): ?><a href="<?= htmlspecialchars(appUrl('public/my_reports.php?scope=authored')) ?>">View in My Reports</a><?php elseif ($showAar): ?><a href="<?= htmlspecialchars($aarUrl) ?>">Write AAR</a><?php endif; ?>
              </div>
            </div>
          </article>
        <?php endif; ?>
        <article class="dashboard-panel panel-wide">
          <div class="panel-heading">
            <h3>Red Team Operations</h3>
            <a href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Open queue</a>
          </div>
          <div class="control-grid">
            <div>
              <span>Awaiting Review</span>
              <strong><?= $counts['submitted_reports'] + $counts['under_review_reports'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Review reports</a>
            </div>
            <div>
              <span>Revision Requests</span>
              <strong><?= $counts['needs_revision_reports'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Track revisions</a>
            </div>
            <div>
              <span>Incidents Needing Response</span>
              <strong><?= count($injectsNeedingResponse) ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">Review map</a>
            </div>
            <div>
              <span>Unread Messages</span>
              <strong><?= (int)$unreadPrivateMessages ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/messages.php')) ?>">Open messages</a>
            </div>
          </div>
        </article>
        <article class="dashboard-panel panel-wide">
          <div class="panel-heading">
            <h3>Review Queue</h3>
            <a href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Open queue</a>
          </div>
          <div class="feed-list dashboard-scroll-feed">
            <?php if (!$reviewQueue): ?><p class="empty-state">No reports are waiting for review.</p><?php endif; ?>
            <?php foreach ($reviewQueue as $report): ?>
              <div class="feed-item">
                <strong><?= htmlspecialchars($report['title']) ?></strong>
                <p><?= htmlspecialchars(dashboardExcerpt(plainReportText($report['body']))) ?></p>
                <small>
                  <span class="status-badge status-<?= htmlspecialchars($report['status']) ?>"><?= htmlspecialchars(reportStatusLabel($report['status'])) ?></span>
                  <?= !empty($report['submitter_name']) ? ' · ' . htmlspecialchars($report['submitter_name']) : '' ?>
                  <?= !empty($report['submitter_sector']) ? ' · ' . htmlspecialchars($report['submitter_sector']) : '' ?>
                </small>
                <?php if (!empty($report['collaborated_roles'])): ?><small>Collaborated with: <?= htmlspecialchars(dashboardExcerpt($report['collaborated_roles'], 90)) ?></small><?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </article>
        <article class="dashboard-panel">
          <div class="panel-heading">
            <h3>Active Conversations</h3>
          </div>
          <div class="feed-list dashboard-scroll-feed">
            <?php if (!$activeChannels): ?><p class="empty-state">No chat activity in the last hour.</p><?php endif; ?>
            <?php foreach ($activeChannels as $channel): ?>
              <div class="feed-item">
                <strong><?= htmlspecialchars(CHAT_CHANNELS[$channel['channel']] ?? $channel['channel']) ?></strong>
                <p><?= (int)$channel['total'] ?> message<?= (int)$channel['total'] === 1 ? '' : 's' ?> in the last hour.</p>
                <small>Last message <?= htmlspecialchars($channel['last_message_at']) ?></small>
                <a href="<?= htmlspecialchars(appUrl('public/chat.php?channel=' . urlencode($channel['channel']))) ?>">Open channel</a>
              </div>
            <?php endforeach; ?>
          </div>
        </article>
        <article class="dashboard-panel">
          <div class="panel-heading">
            <h3>Incidents Needing Response</h3>
            <a href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">Map</a>
          </div>
          <div class="feed-list dashboard-scroll-feed">
            <?php if (!$injectsNeedingResponse): ?><p class="empty-state">No released incidents are waiting for a report response.</p><?php endif; ?>
            <?php foreach ($injectsNeedingResponse as $inject): ?>
              <div class="feed-item">
                <strong><a href="<?= htmlspecialchars(appUrl('public/submit_report.php?inject_id=' . (int)$inject['id'])) ?>"><?= htmlspecialchars($inject['title']) ?></a></strong>
                <p><?= htmlspecialchars(dashboardExcerpt($inject['description'])) ?></p>
                <small>Day <?= (int)$inject['release_day'] ?> · <?= htmlspecialchars($inject['location']) ?></small>
              </div>
            <?php endforeach; ?>
          </div>
        </article>
      </section>
    <?php elseif ($viewRole === 'admin'): ?>
      <section class="role-dashboard">
        <article class="dashboard-panel panel-wide">
          <div class="panel-heading">
            <h3>Platform Overview</h3>
            <a href="<?= htmlspecialchars(appUrl('public/setup_wizard.php')) ?>">Setup wizard</a>
          </div>
          <div class="control-grid">
            <div>
              <span>Participants</span>
              <strong><?= $counts['participants'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/manage_roles.php')) ?>">Manage roles</a>
            </div>
            <div>
              <span>Active Users</span>
              <strong><?= $counts['active_users'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/presence.php')) ?>">Presence</a>
            </div>
            <div>
              <span>Total Reports</span>
              <strong><?= $counts['reports'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/reports.php')) ?>">Reports</a>
            </div>
            <div>
              <span>Review Pressure</span>
              <strong><?= $counts['submitted_reports'] + $counts['under_review_reports'] + $counts['needs_revision_reports'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Review queue</a>
            </div>
            <div>
              <span>Released News</span>
              <strong><?= $counts['released_news'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/post_news.php')) ?>">News schedule</a>
            </div>
            <div>
              <span>Map Incidents</span>
              <strong><?= $counts['injects'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/post_inject.php')) ?>">Manage incidents</a>
            </div>
            <div>
              <span>Chat Posts</span>
              <strong><?= $counts['messages'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/chat.php')) ?>">Chat</a>
            </div>
            <div>
              <span>Activity Events</span>
              <strong><?= $counts['activity'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/activity.php')) ?>">Activity</a>
            </div>
          </div>
        </article>
        <article class="dashboard-panel panel-wide">
          <div class="panel-heading">
            <h3>Control Cell</h3>
            <a href="<?= htmlspecialchars(appUrl('public/admin.php')) ?>">Admin console</a>
          </div>
          <div class="control-grid">
            <div>
              <span>Simulation State</span>
              <strong><?= htmlspecialchars(simulationStateLabel($currentState)) ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/simulation_control.php')) ?>">Update state</a>
            </div>
            <div>
              <span>Simulation Day</span>
              <strong><?= (int)$currentDay ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/simulation_control.php')) ?>">Advance day</a>
            </div>
            <div>
              <span>Queued News</span>
              <strong><?= $counts['queued_news'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/post_news.php')) ?>">News schedule</a>
            </div>
            <div>
              <span>Review Queue</span>
              <strong><?= $counts['submitted_reports'] + $counts['under_review_reports'] + $counts['needs_revision_reports'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Review</a>
            </div>
            <div>
              <span>Map Flags</span>
              <strong><?= $counts['injects'] ?></strong>
              <a href="<?= htmlspecialchars(appUrl('public/post_inject.php')) ?>">Manage incidents</a>
            </div>
          </div>
        </article>
      </section>
    <?php endif; ?>

    <section class="metric-strip" aria-label="Simulation status">
      <article>
        <span>Reports</span>
        <strong><?= $counts['reports'] ?></strong>
        <small><?= $counts['draft_reports'] ?> draft · <?= $counts['submitted_reports'] ?> submitted · <?= $counts['under_review_reports'] ?> in review</small>
      </article>
      <article>
        <span>Logged In</span>
        <strong><?= $counts['active_users'] ?></strong>
        <small>active in the last 15 minutes</small>
      </article>
      <article>
        <span>Report Outcomes</span>
        <strong><?= $counts['accepted_reports'] + $counts['rejected_reports'] + $counts['needs_revision_reports'] + $counts['finalized_reports'] ?></strong>
        <small><?= $counts['accepted_reports'] ?> accepted · <?= $counts['rejected_reports'] ?> rejected · <?= $counts['needs_revision_reports'] ?> needs revision · <?= $counts['finalized_reports'] ?> finalized</small>
      </article>
      <article>
        <span>Needs Revision</span>
        <strong><?= $counts['needs_revision_reports'] ?></strong>
        <small>reports returned</small>
      </article>
      <article>
        <span>Accepted</span>
        <strong><?= $counts['accepted_reports'] ?></strong>
        <small>approved reports</small>
      </article>
      <article>
        <span>Messages</span>
        <strong><?= $counts['messages'] ?></strong>
        <small>coordination posts</small>
      </article>
      <article>
        <span>Map Flags</span>
        <strong><?= $counts['injects'] ?></strong>
        <small>geolocated incidents</small>
      </article>
      <article>
        <span>Timeline</span>
        <strong><?= $counts['events'] ?></strong>
        <small>scenario events</small>
      </article>
      <article>
        <span>News</span>
        <strong><?= $counts['released_news'] ?></strong>
        <small>released through day <?= (int)$currentDay ?></small>
      </article>
      <article>
        <span>Activity</span>
        <strong><?= $counts['activity'] ?></strong>
        <small>logged events</small>
      </article>
      <article>
        <span>Notifications</span>
        <strong><?= $counts['unread_notifications'] ?></strong>
        <small>unread for you</small>
      </article>
      <article>
        <span>Roster</span>
        <strong><?= $counts['participants'] ?></strong>
        <small>participants</small>
      </article>
    </section>

    <section class="dashboard-grid">
      <article class="dashboard-panel panel-full dashboard-map-panel">
        <div class="panel-heading">
          <h3>Live Incident Map</h3>
          <a href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">Open map</a>
        </div>
        <div id="dashboard-map" class="dashboard-map"></div>
        <p class="form-note">Showing map incidents released through day <?= (int)$currentDay ?>.<?php if ($dashboardUnlocatedCount > 0): ?> <a href="<?= htmlspecialchars(appUrl('public/map_live.php#unlocated-incidents')) ?>"><?= (int)$dashboardUnlocatedCount ?> active incident<?= $dashboardUnlocatedCount === 1 ? ' has' : 's have' ?> no map location — view list</a><?php endif; ?></p>
      </article>

      <article class="dashboard-panel panel-full">
        <div class="panel-heading">
          <h3>Current Incidents</h3>
          <a href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">Open map</a>
        </div>
        <div class="feed-list scroll-feed inject-scroll-feed">
          <?php if (!$latestIncidents): ?>
            <p class="empty-state">No incidents have been published yet.</p>
          <?php endif; ?>
          <?php foreach ($latestIncidents as $inject): ?>
            <div class="feed-item inject-feed inject-feed-wide <?= empty($inject['image_path']) ? 'inject-feed-text' : '' ?>">
              <?php if (!empty($inject['image_path'])): ?>
                <img src="<?= htmlspecialchars(appResourceUrl($inject['image_path'])) ?>" alt="<?= htmlspecialchars($inject['title']) ?>">
              <?php endif; ?>
              <div>
                <strong><?= htmlspecialchars($inject['title']) ?></strong>
                <p><?= htmlspecialchars($inject['description']) ?></p>
                <small>Day <?= (int)$inject['release_day'] ?> · <?= htmlspecialchars($inject['location']) ?> · <?= htmlspecialchars($inject['created_at']) ?></small>
                <a href="<?= htmlspecialchars(appUrl('public/submit_report.php?inject_id=' . (int)$inject['id'])) ?>">Submit report for this incident</a>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </article>

      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h3>My Notifications</h3>
          <a href="<?= htmlspecialchars(appUrl('public/notifications.php')) ?>">Open inbox</a>
        </div>
        <div class="feed-list dashboard-scroll-feed">
          <?php if (!$latestNotifications): ?><p class="empty-state">No notifications yet.</p><?php endif; ?>
          <?php foreach ($latestNotifications as $notification): ?>
            <div class="feed-item notification-preview <?= (int)$notification['is_read'] === 0 ? 'unread' : '' ?>">
              <strong><?= htmlspecialchars($notification['title']) ?></strong>
              <?php if (!empty($notification['body'])): ?><p><?= htmlspecialchars(dashboardExcerpt($notification['body'])) ?></p><?php endif; ?>
              <small><?= htmlspecialchars($notification['created_at']) ?></small>
              <?php $notificationUrl = safeRelatedUrl($notification['related_url'] ?? null); ?>
              <?php if ($notificationUrl): ?>
                <a href="<?= htmlspecialchars(appUrl($notificationUrl)) ?>">Open</a>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </article>

      <article class="dashboard-panel">
        <div class="panel-heading">
          <h3>Reports</h3>
          <a href="<?= htmlspecialchars(appUrl('public/reports.php')) ?>">View all</a>
        </div>
        <div class="feed-list dashboard-scroll-feed">
          <?php if (!$latestReports): ?><p class="empty-state">No reports yet.</p><?php endif; ?>
          <?php foreach ($latestReports as $report): ?>
            <div class="feed-item">
              <strong><a href="<?= htmlspecialchars(appUrl('public/report_view.php?id=' . (int)$report['id'])) ?>"><?= htmlspecialchars($report['title']) ?></a></strong>
              <p><?= htmlspecialchars(dashboardExcerpt(plainReportText($report['body']))) ?></p>
              <small><?= htmlspecialchars(reportStatusLabel($report['status'])) ?><?= !empty($report['submitter_name']) ? ' · ' . htmlspecialchars($report['submitter_name']) : '' ?><?= !empty($report['submitter_sector']) ? ' · ' . htmlspecialchars($report['submitter_sector']) : '' ?></small>
              <?php if (!empty($report['collaborated_roles'])): ?><small>Collaborated with: <?= htmlspecialchars(dashboardExcerpt($report['collaborated_roles'], 90)) ?></small><?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </article>

      <article class="dashboard-panel">
        <div class="panel-heading">
          <h3>Dispatch Chat</h3>
          <a id="dashboard-open-chat" href="<?= htmlspecialchars(appUrl('public/chat.php?channel=' . urlencode($dashboardChatChannel))) ?>">Open chat</a>
        </div>
        <nav class="channel-tabs compact-tabs" aria-label="Dashboard chat channels">
          <?php foreach ($dashboardChatChannels as $channelKey => $channelLabel): ?>
            <?php
              $channelQuery = 'chat_channel=' . urlencode($channelKey) . ($viewRole !== $userRole ? '&view=' . urlencode($viewRole) : '');
              $ajaxQuery = 'ajax=dashboard_chat&chat_channel=' . urlencode($channelKey);
            ?>
            <a
              class="dashboard-chat-tab <?= $dashboardChatChannel === $channelKey ? 'active' : '' ?>"
              href="<?= htmlspecialchars(appUrl('?' . $channelQuery)) ?>"
              data-feed-url="<?= htmlspecialchars(appUrl('?' . $ajaxQuery)) ?>"
              data-open-url="<?= htmlspecialchars(appUrl('public/chat.php?channel=' . urlencode($channelKey))) ?>"
              data-browser-url="<?= htmlspecialchars(appUrl('?' . $channelQuery)) ?>"
            ><?= htmlspecialchars($channelLabel) ?></a>
          <?php endforeach; ?>
        </nav>
        <div id="dashboard-chat-feed" class="feed-list dashboard-scroll-feed">
          <?php renderDashboardChatFeed($latestMessages); ?>
        </div>
      </article>

      <article class="dashboard-panel">
        <div class="panel-heading">
          <h3>Scenario News</h3>
          <a href="<?= htmlspecialchars(appUrl('public/news.php')) ?>">Read news</a>
        </div>
        <div class="feed-list dashboard-scroll-feed">
          <?php if (!$latestNews): ?><p class="empty-state">No news injects yet.</p><?php endif; ?>
          <?php foreach ($latestNews as $item): ?>
            <div class="feed-item">
              <strong><a href="<?= htmlspecialchars(appUrl('public/news_article.php?id=' . (int)$item['id'])) ?>"><?= htmlspecialchars($item['headline']) ?></a></strong>
              <p><?= htmlspecialchars(dashboardExcerpt($item['body'])) ?></p>
              <small>Day <?= (int)$item['release_day'] ?><?= $item['source_date'] ? ' · ' . htmlspecialchars($item['source_date']) : '' ?></small>
            </div>
          <?php endforeach; ?>
          <a class="feed-footer-link" href="<?= htmlspecialchars(appUrl('public/news.php')) ?>">Read all news</a>
        </div>
      </article>

      <article class="dashboard-panel">
        <div class="panel-heading">
          <h3>Timeline</h3>
          <a href="<?= htmlspecialchars(appUrl('public/timeline.php')) ?>">Open timeline</a>
        </div>
        <div class="feed-list dashboard-scroll-feed">
          <?php if (!$latestEvents): ?><p class="empty-state">No timeline events yet.</p><?php endif; ?>
          <?php foreach ($latestEvents as $event): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars($event['title']) ?></strong>
              <p><?= htmlspecialchars(dashboardExcerpt($event['description'])) ?></p>
              <small><?= htmlspecialchars($event['created_at']) ?></small>
            </div>
          <?php endforeach; ?>
          <a class="feed-footer-link" href="<?= htmlspecialchars(appUrl('public/timeline.php')) ?>">See full timeline</a>
        </div>
      </article>

      <article class="dashboard-panel">
        <div class="panel-heading">
          <h3>Recent Roster</h3>
          <a href="<?= htmlspecialchars(appUrl('public/roster.php')) ?>">View roster</a>
        </div>
        <div class="feed-list dashboard-scroll-feed">
          <?php if (!$participants): ?><p class="empty-state">No participants yet.</p><?php endif; ?>
          <?php foreach ($participants as $participant): ?>
            <div class="feed-item">
              <strong><a href="<?= htmlspecialchars(appUrl('public/profile.php?id=' . (int)$participant['id'])) ?>"><?= htmlspecialchars($participant['full_name']) ?></a></strong>
              <p><?= htmlspecialchars($participant['position']) ?></p>
              <small><?= htmlspecialchars($auth->getRoles()[$participant['role']] ?? $participant['role']) ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      </article>

      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h3>Activity Feed</h3>
          <a href="<?= htmlspecialchars(appUrl('public/activity.php')) ?>">View all</a>
        </div>
        <div class="feed-list activity-feed dashboard-scroll-feed">
          <?php if (!$activityEvents): ?><p class="empty-state">No activity has been recorded yet.</p><?php endif; ?>
          <?php foreach ($activityEvents as $event): ?>
            <div class="feed-item activity-item activity-<?= htmlspecialchars($event['event_type']) ?>">
              <strong><?= htmlspecialchars($event['title']) ?></strong>
              <?php if (!empty($event['body'])): ?><p><?= htmlspecialchars(dashboardExcerpt($event['body'])) ?></p><?php endif; ?>
              <small>
                <?= htmlspecialchars($event['created_at']) ?>
                <?= $event['actor_name'] ? ' · ' . htmlspecialchars($event['actor_name']) : '' ?>
              </small>
              <?php $activityUrl = safeRelatedUrl($event['related_url'] ?? null); ?>
              <?php if ($activityUrl): ?>
                <a href="<?= htmlspecialchars(appUrl($activityUrl)) ?>">Open</a>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <a class="feed-footer-link" href="<?= htmlspecialchars(appUrl('public/activity.php')) ?>">See full activity feed</a>
        </div>
      </article>
    </section>
  </main>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script>
    const dashboardMapEl = document.getElementById('dashboard-map');
    if (dashboardMapEl && window.L) {
      const map = L.map('dashboard-map', { preferCanvas: true }).setView([40.7128, -74.0060], 10);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
      }).addTo(map);
      const points = <?= json_encode($dashboardMapPoints, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
      const canSubmitReport = true;
      const intensityOverlayUrl = <?= json_encode(appUrl('assets/uploads/map-injects/intensity-overlay.kml')) ?>;
      const escapeHtml = value => String(value).replace(/[&<>"']/g, char => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
      }[char]));
      const flagIcon = L.divIcon({
        className: '',
        html: '<span class="incident-flag" aria-hidden="true"></span>',
        iconSize: [28, 32],
        iconAnchor: [9, 32],
        popupAnchor: [8, -28]
      });
      const fallbackIntensityLayers = [];
      const addIntensityArea = (point, lat, lng) => {
        const intensity = Math.max(1, Math.min(5, Number(point.releaseDay) || 1));
        const progress = (intensity - 1) / 4;
        const hue = 48 - (progress * 38);
        const radius = 260 + (intensity * 150);
        const layer = L.circle([lat, lng], {
          radius,
          color: `hsl(${hue} 88% 56%)`,
          weight: 1.5,
          opacity: 0.48,
          fillColor: `hsl(${hue} 88% 56%)`,
          fillOpacity: 0.1 + (progress * 0.09),
          interactive: false
        }).addTo(map);
        fallbackIntensityLayers.push(layer);
      };
      const bounds = [];
      const addMarker = (point, lat, lng) => {
        addIntensityArea(point, lat, lng);
        const image = point.imageUrl ? `<img src="${escapeHtml(point.imageUrl)}" alt="${escapeHtml(point.title)}">` : '';
        const reportLink = canSubmitReport ? `<p><a href="<?= htmlspecialchars(appUrl('public/submit_report.php')) ?>?inject_id=${encodeURIComponent(point.id)}">Submit report for this incident</a></p>` : '';
        const popup = `<div class="inject-popup"><h3>${escapeHtml(point.title)}</h3><p>${escapeHtml(point.description)}</p><small>Day ${escapeHtml(point.releaseDay)} · ${escapeHtml(point.location)}</small>${reportLink}${image}</div>`;
        L.marker([lat, lng], { icon: flagIcon }).addTo(map).bindPopup(popup);
        bounds.push([lat, lng]);
      };
      const loadIntensityOverlay = () => fetch(intensityOverlayUrl)
        .then(response => response.ok ? response.text() : Promise.reject(new Error('Intensity overlay unavailable')))
        .then(kmlText => {
          const document = new DOMParser().parseFromString(kmlText, 'application/xml');
          if (document.querySelector('parsererror')) {
            throw new Error('Invalid intensity overlay');
          }
          Array.from(document.getElementsByTagNameNS('*', 'Polygon')).forEach(polygon => {
            const coordinateNode = polygon.getElementsByTagNameNS('*', 'coordinates')[0];
            const coordinates = coordinateNode?.textContent.trim().split(/\s+/).map(pair => {
              const [lng, lat] = pair.split(',').map(Number);
              return Number.isFinite(lat) && Number.isFinite(lng) ? [lat, lng] : null;
            }).filter(Boolean);
            if (coordinates?.length > 2) {
              const polyStyle = polygon.parentElement?.getElementsByTagNameNS('*', 'PolyStyle')[0];
              const style = polyStyle?.getElementsByTagNameNS('*', 'color')[0]?.textContent.trim() || 'aa1f7fff';
              const alpha = parseInt(style.slice(0, 2), 16) / 255;
              const blue = parseInt(style.slice(2, 4), 16);
              const green = parseInt(style.slice(4, 6), 16);
              const red = parseInt(style.slice(6, 8), 16);
              L.polygon(coordinates, {
                color: `rgb(${red} ${green} ${blue})`,
                weight: 1,
                opacity: Math.min(0.75, alpha + 0.15),
                fillColor: `rgb(${red} ${green} ${blue})`,
                fillOpacity: Math.min(0.52, alpha * 0.62),
                interactive: false
              }).addTo(map);
            }
          });
          fallbackIntensityLayers.forEach(layer => map.removeLayer(layer));
        })
        .catch(() => {});
      loadIntensityOverlay();
      const geocodeCacheKey = location => `sim-geocode:${location.trim().toLowerCase()}`;
      const geocodeAddress = point => {
        const cached = localStorage.getItem(geocodeCacheKey(point.location));
        if (cached) {
          try {
            const coordinates = JSON.parse(cached);
            if (Number.isFinite(coordinates.lat) && Number.isFinite(coordinates.lng)) {
              addMarker(point, coordinates.lat, coordinates.lng);
              return Promise.resolve();
            }
          } catch (error) {
            localStorage.removeItem(geocodeCacheKey(point.location));
          }
        }

        return fetch(`https://nominatim.openstreetmap.org/search?format=json&limit=1&q=${encodeURIComponent(point.location)}`)
        .then(response => response.ok ? response.json() : [])
        .then(results => {
          if (Array.isArray(results) && results.length > 0) {
            const lat = Number(results[0].lat);
            const lng = Number(results[0].lon);
            if (Number.isFinite(lat) && Number.isFinite(lng)) {
              localStorage.setItem(geocodeCacheKey(point.location), JSON.stringify({ lat, lng }));
              addMarker(point, lat, lng);
            }
          }
        })
        .catch(() => {});
      };
      const geocodeQueue = [];
      points.forEach(point => {
        if (point.lat !== null && point.lng !== null) {
          addMarker(point, point.lat, point.lng);
        } else {
          geocodeQueue.push(point);
        }
      });
      if (bounds.length > 0) {
        map.fitBounds(bounds, { padding: [24, 24], maxZoom: 13 });
      }
      geocodeQueue.reduce((queue, point, index) => queue.then(() => {
        const wait = index === 0 ? Promise.resolve() : new Promise(resolve => setTimeout(resolve, 1100));
        return wait.then(() => geocodeAddress(point));
      }), Promise.resolve())
        .then(() => {
          if (geocodeQueue.length > 0 && bounds.length > 0) {
            map.fitBounds(bounds, { padding: [24, 24], maxZoom: 13 });
          }
        });
      setTimeout(() => map.invalidateSize(), 200);
    }

    const dashboardChatFeed = document.getElementById('dashboard-chat-feed');
    const dashboardOpenChat = document.getElementById('dashboard-open-chat');
    const dashboardChatTabs = document.querySelectorAll('.dashboard-chat-tab');
    dashboardChatTabs.forEach(tab => {
      tab.addEventListener('click', event => {
        event.preventDefault();
        const feedUrl = tab.dataset.feedUrl;
        if (!feedUrl || !dashboardChatFeed) {
          window.location.href = tab.href;
          return;
        }

        dashboardChatFeed.setAttribute('aria-busy', 'true');
        fetch(feedUrl, { headers: { 'X-Requested-With': 'fetch' } })
          .then(response => {
            if (!response.ok) {
              throw new Error('Chat channel could not be loaded.');
            }
            return response.text();
          })
          .then(html => {
            dashboardChatFeed.innerHTML = html;
            dashboardChatTabs.forEach(item => item.classList.remove('active'));
            tab.classList.add('active');
            if (dashboardOpenChat && tab.dataset.openUrl) {
              dashboardOpenChat.href = tab.dataset.openUrl;
            }
            if (tab.dataset.browserUrl && window.history && window.history.replaceState) {
              window.history.replaceState(null, '', tab.dataset.browserUrl);
            }
          })
          .catch(() => {
            window.location.href = tab.href;
          })
          .finally(() => {
            dashboardChatFeed.removeAttribute('aria-busy');
          });
      });
    });
  </script>
</body>
</html>
