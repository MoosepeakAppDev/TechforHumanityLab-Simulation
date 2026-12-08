<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

$uploadDirs = [
    'Map inject uploads' => dirname(__DIR__) . '/assets/uploads/map-injects',
    'Media library uploads' => dirname(__DIR__) . '/assets/uploads/media-library',
    'Profile picture uploads' => dirname(__DIR__) . '/assets/uploads/profile-pictures',
];
$checks = [
    'PHP runtime' => [
        'Server runs PHP 8.x or newer.',
        'PDO MySQL extension is enabled.',
        'File uploads are enabled and upload_max_filesize supports CSV/image uploads.',
        'ZipArchive is enabled for full backup ZIP downloads and ZIP restore uploads.',
        'display_errors is off in production.',
    ],
    'Database' => [
        'Configured database user can SELECT, INSERT, UPDATE, DELETE, CREATE, and ALTER.',
        'Application loads without schema upgrade errors.',
        'Simulation settings table contains current_day and simulation_state.',
        'A full debrief CSV downloads successfully.',
        'A backup restore test completes on non-production data.',
    ],
    'File permissions' => [
        'Web server can write to assets/uploads/map-injects.',
        'Web server can write to assets/uploads/media-library.',
        'Uploaded images render through public URLs.',
        'Upload folders contain .htaccess rules that disable directory indexes and deny PHP-like files.',
        'Large CSV uploads fail gracefully if they exceed limits.',
    ],
    'Security' => [
        'Site is served over HTTPS.',
        'Browser security headers are present, including Content-Security-Policy and X-Content-Type-Options.',
        'Initial admin password has been changed and is not shared.',
        'Student default passwords force a first-login change.',
        'Admin pages redirect non-admin users.',
        'Backup and export CSVs are downloaded only by admins and stored securely after download.',
        'CSV imports reject non-CSV uploads and image paths outside approved upload folders or HTTPS URLs.',
    ],
    'Live operation' => [
        'Dashboard loads on instructor laptop, classroom display, tablet, and phone.',
        'Chat posts without full-page errors.',
        'Map tiles and inject markers load in the classroom network.',
        'Private messages and notifications update correctly.',
        'Reset requires the backup and reset confirmation checkboxes.',
    ],
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Deployment Validation</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div>
      <h1>Deployment Validation</h1>
      <p>Server readiness before classroom use</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="metric-strip deployment-metrics">
      <article><span>PHP</span><strong><?= htmlspecialchars(PHP_VERSION) ?></strong><small>runtime version</small></article>
      <article><span>PDO MySQL</span><strong><?= extension_loaded('pdo_mysql') ? 'Yes' : 'No' ?></strong><small>database driver</small></article>
      <article><span>ZipArchive</span><strong><?= class_exists('ZipArchive') ? 'Yes' : 'No' ?></strong><small>ZIP backup/restore support</small></article>
      <?php foreach ($uploadDirs as $label => $dir): ?>
        <article><span><?= htmlspecialchars($label) ?></span><strong><?= is_dir($dir) && is_writable($dir) ? 'Writable' : 'Check' ?></strong><small><?= htmlspecialchars(str_replace(dirname(__DIR__) . '/', '', $dir)) ?></small></article>
      <?php endforeach; ?>
    </section>

    <section class="dashboard-panel deployment-note">
      <h2>Readiness Checklist</h2>
      <p class="form-note">These checkboxes are a local browser checklist for the instructor or administrator doing deployment validation. They are saved on this device only and are not submitted to the server.</p>
    </section>

    <section class="dashboard-grid deployment-checklist-grid">
      <?php foreach ($checks as $heading => $items): ?>
        <article class="dashboard-panel">
          <h2><?= htmlspecialchars($heading) ?></h2>
          <?php foreach ($items as $index => $item): ?>
            <label class="checkbox-row reset-option">
              <input type="checkbox" data-key="<?= htmlspecialchars($heading . ':' . $index) ?>">
              <span><?= htmlspecialchars($item) ?></span>
            </label>
          <?php endforeach; ?>
        </article>
      <?php endforeach; ?>
    </section>
  </main>
  <script>
    document.querySelectorAll('[data-key]').forEach((box) => {
      const key = 'sim-deploy:' + box.dataset.key;
      box.checked = localStorage.getItem(key) === '1';
      box.addEventListener('change', () => localStorage.setItem(key, box.checked ? '1' : '0'));
    });
  </script>
</body>
</html>
