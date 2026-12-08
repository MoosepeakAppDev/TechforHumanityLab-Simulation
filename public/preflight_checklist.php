<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

$sections = [
    'Admin setup' => [
        'Confirm simulation state starts as Not Started.',
        'Upload or verify the class roster and assigned simulation roles.',
        'Confirm all student accounts require first-login password change.',
        'Review report deadlines and simulation day settings.',
        'Confirm rubric criteria, weights, and max scores.',
        'Save or apply the correct scenario template.',
    ],
    'Scenario content' => [
        'Upload or verify timed-release news articles for all exercise days.',
        'Download the news CSV and confirm dates/release days look right.',
        'Upload or verify map incidents with titles, descriptions, images, locations, and release days.',
        'Open the live map and confirm released injects display correctly.',
        'Confirm media library images render and have useful titles/alt text.',
    ],
    'Student workflow' => [
        'Log in as a test student and change the default password.',
        'Confirm dashboard, briefing, news, map, chat, and messages are reachable on mobile and desktop.',
        'Submit a test report with collaboration roles and a deadline window.',
        'Edit the test report and confirm version history is preserved.',
        'Submit a private message and open the reply thread.',
        'Submit a final reflection when the exercise is complete.',
    ],
    'Red team / instructor workflow' => [
        'Log in as red team and confirm review queue access.',
        'Add feedback and rubric scores to a test report.',
        'Mark a report accepted, rejected, and needs revision in separate tests.',
        'Confirm notifications are generated for report review and revision requests.',
        'Add an observer note to a report, inject, student, and day.',
        'Send a teacher broadcast to all students, red team, and one sector.',
    ],
    'Live exercise controls' => [
        'Switch state from Not Started to Active and confirm submissions unlock.',
        'Pause the simulation and confirm student submissions/chat/messages lock.',
        'Advance the simulation day and confirm day-based news/injects release.',
        'Open sector dashboard, presence page, audit log, and debrief dashboard.',
        'Download full backup CSV before reset.',
        'Run a test reset only after confirming backups are made.',
    ],
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Preflight Checklist</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div>
      <h1>Preflight Checklist</h1>
      <p>End-to-end rehearsal before a live simulation</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="panel-map">
      <div class="panel-copy">
        <h2>Run this once before class</h2>
        <p>These checks follow the full path from setup to student activity, red-team review, export, reset, and restore.</p>
      </div>
      <div class="panel-badges">
        <span>Setup</span><span>Student Flow</span><span>Review</span><span>Reset</span>
      </div>
    </section>
    <section class="dashboard-grid">
      <?php foreach ($sections as $heading => $items): ?>
        <article class="dashboard-panel">
          <h2><?= htmlspecialchars($heading) ?></h2>
          <div class="checklist" data-checklist="<?= htmlspecialchars($heading) ?>">
            <?php foreach ($items as $index => $item): ?>
              <label class="checkbox-row reset-option">
                <input type="checkbox" data-key="<?= htmlspecialchars($heading . ':' . $index) ?>">
                <span><?= htmlspecialchars($item) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  </main>
  <script>
    document.querySelectorAll('[data-key]').forEach((box) => {
      const key = 'sim-preflight:' + box.dataset.key;
      box.checked = localStorage.getItem(key) === '1';
      box.addEventListener('change', () => localStorage.setItem(key, box.checked ? '1' : '0'));
    });
  </script>
</body>
</html>
