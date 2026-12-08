<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

function healthStatus(bool $ok, string $okText = 'Ready', string $failText = 'Needs Attention'): array {
    return ['ok' => $ok, 'label' => $ok ? $okText : $failText, 'class' => $ok ? 'status-accepted' : 'status-needs_revision'];
}

function healthCheckUrl(string $url): bool {
    $context = stream_context_create([
        'http' => [
            'method' => 'HEAD',
            'timeout' => 3,
            'ignore_errors' => true,
        ],
    ]);
    $headers = @get_headers($url, false, $context);
    if (!$headers || !isset($headers[0])) {
        return false;
    }

    return preg_match('/\s(2\d\d|3\d\d)\s/', (string)$headers[0]) === 1;
}

function writableFolderStatus(string $relativePath): array {
    $path = dirname(__DIR__) . '/' . trim($relativePath, '/');
    if (!is_dir($path)) {
        @mkdir($path, 0755, true);
    }
    return [
        'path' => $relativePath,
        'exists' => is_dir($path),
        'writable' => is_dir($path) && is_writable($path),
    ];
}

$dbOk = true;
$dbMessage = 'Connected to ' . DB_NAME . ' on ' . DB_HOST;
try {
    $pdo->query('SELECT 1');
} catch (Throwable $e) {
    $dbOk = false;
    $dbMessage = $e->getMessage();
}

$uploadFolders = [
    writableFolderStatus('assets/uploads'),
    writableFolderStatus('assets/uploads/map-injects'),
    writableFolderStatus('assets/uploads/media-library'),
    writableFolderStatus('assets/uploads/profile-pictures'),
];
$allUploadsWritable = count(array_filter($uploadFolders, static fn($folder) => $folder['exists'] && $folder['writable'])) === count($uploadFolders);
$zipAvailable = class_exists('ZipArchive');
$mapTilesReachable = healthCheckUrl('https://tile.openstreetmap.org/0/0/0.png');
$emailReady = function_exists('mail');
$lastBackup = $pdo->query("SELECT created_at FROM activity_events WHERE event_type IN ('backup_downloaded', 'backup_restored') ORDER BY created_at DESC LIMIT 1")->fetchColumn();
$lastBackupText = $lastBackup ? (string)$lastBackup : 'No backup activity recorded';
$notificationCount = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
$openAlerts = (int)$pdo->query('SELECT COUNT(*) FROM instructor_alerts WHERE is_resolved = 0')->fetchColumn();

$checks = [
    [
        'title' => 'PHP Version',
        'detail' => PHP_VERSION,
        'status' => healthStatus(version_compare(PHP_VERSION, '8.0.0', '>='), 'Modern PHP', 'Upgrade Recommended'),
    ],
    [
        'title' => 'Database Connection',
        'detail' => $dbMessage,
        'status' => healthStatus($dbOk, 'Connected', 'Connection Failed'),
    ],
    [
        'title' => 'Upload Folders',
        'detail' => implode(' · ', array_map(static fn($folder) => $folder['path'] . ': ' . ($folder['writable'] ? 'writable' : 'not writable'), $uploadFolders)),
        'status' => healthStatus($allUploadsWritable, 'Writable', 'Fix Permissions'),
    ],
    [
        'title' => 'ZipArchive',
        'detail' => $zipAvailable ? 'ZIP backups and restores are available.' : 'Enable the PHP ZipArchive extension for ZIP backups/restores.',
        'status' => healthStatus($zipAvailable, 'Available', 'Missing'),
    ],
    [
        'title' => 'Map Tiles',
        'detail' => $mapTilesReachable ? 'OpenStreetMap tile endpoint responded.' : 'Tile check failed from this server. Client browsers may still load tiles.',
        'status' => healthStatus($mapTilesReachable, 'Reachable', 'Check Network'),
    ],
    [
        'title' => 'Email / Notification Readiness',
        'detail' => 'In-app notifications: ' . $notificationCount . ' total. PHP mail(): ' . ($emailReady ? 'available' : 'not available') . '.',
        'status' => healthStatus($emailReady, 'Mail Function Available', 'In-App Only'),
    ],
    [
        'title' => 'Last Backup',
        'detail' => $lastBackupText,
        'status' => healthStatus((bool)$lastBackup, 'Recorded', 'Download Backup'),
    ],
    [
        'title' => 'Instructor Alerts',
        'detail' => $openAlerts . ' open alert' . ($openAlerts === 1 ? '' : 's') . '.',
        'status' => healthStatus($openAlerts === 0, 'Clear', 'Review Alerts'),
    ],
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>System Health</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>System Health</h1><p>Deployment confidence checks for live exercise use</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="dashboard-grid">
      <?php foreach ($checks as $check): ?>
        <article class="dashboard-panel health-card">
          <div class="panel-heading">
            <h2><?= htmlspecialchars($check['title']) ?></h2>
            <span class="status-badge <?= htmlspecialchars($check['status']['class']) ?>"><?= htmlspecialchars($check['status']['label']) ?></span>
          </div>
          <p><?= htmlspecialchars($check['detail']) ?></p>
        </article>
      <?php endforeach; ?>
    </section>
    <section class="card">
      <h2>Useful Admin Actions</h2>
      <div class="role-link-list">
        <a href="<?= htmlspecialchars(appUrl('public/debrief_export.php?format=zip')) ?>">Download Full Backup ZIP</a>
        <a href="<?= htmlspecialchars(appUrl('public/instructor_alerts.php')) ?>">Review Instructor Alerts</a>
        <a href="<?= htmlspecialchars(appUrl('public/deployment_validation.php')) ?>">Open Deployment Validation</a>
        <a href="<?= htmlspecialchars(appUrl('public/backup_restore.php')) ?>">Backup / Restore</a>
      </div>
    </section>
  </main>
</body>
</html>
