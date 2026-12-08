<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$sector = positionSectorLabel($pdo, (string)($user['position'] ?? ''));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Student Quick Start</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div>
      <h1>Student Quick Start</h1>
      <p><?= htmlspecialchars($user['position']) ?> · <?= htmlspecialchars($sector) ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="panel-map">
      <div class="panel-copy">
        <h2>Start here during the exercise</h2>
        <p>Use the dashboard as your home base. Watch news, map incidents, chat, and report feedback as the scenario changes.</p>
      </div>
      <div class="panel-badges">
        <span>Dashboard</span><span>Chat</span><span>Reports</span><span>Reflection</span>
      </div>
    </section>

    <section class="dashboard-actions quickstart-actions" aria-label="Student quick links">
      <a class="action-tile action-primary" href="<?= htmlspecialchars(appUrl()) ?>">Dashboard</a>
      <a class="action-tile action-primary" href="<?= htmlspecialchars(appUrl('public/briefing.php')) ?>">Briefing</a>
      <a class="action-tile action-primary" href="<?= htmlspecialchars(appUrl('public/news.php')) ?>">News</a>
      <a class="action-tile action-primary" href="<?= htmlspecialchars(appUrl('public/map_live.php')) ?>">Live Map</a>
      <a class="action-tile action-primary" href="<?= htmlspecialchars(appUrl('public/chat.php')) ?>">Chat</a>
      <a class="action-tile action-primary" href="<?= htmlspecialchars(appUrl('public/submit_report.php')) ?>">Submit Report</a>
      <a class="action-tile" href="<?= htmlspecialchars(appUrl('public/my_reports.php')) ?>">My Reports</a>
      <a class="action-tile" href="<?= htmlspecialchars(appUrl('public/messages.php')) ?>">Messages</a>
      <a class="action-tile" href="<?= htmlspecialchars(appUrl('public/reflection.php')) ?>">Daily Reflection</a>
    </section>

    <section class="dashboard-grid quickstart-steps">
      <article class="dashboard-panel">
        <h2>1. Log In</h2>
        <ul>
          <li>Use the account your instructor provided.</li>
          <li>Change the temporary password when prompted, then use a unique password you do not share.</li>
          <li>Confirm your assigned role appears correctly on the dashboard.</li>
        </ul>
      </article>
      <article class="dashboard-panel">
        <h2>2. Monitor Scenario Inputs</h2>
        <ul>
          <li>Read the briefing before you act.</li>
          <li>Check news as new simulation days are released.</li>
          <li>Use the live map for incident flags, locations, images, and descriptions.</li>
          <li>Review the timeline to understand event order.</li>
        </ul>
      </article>
      <article class="dashboard-panel">
        <h2>3. Coordinate</h2>
        <ul>
          <li>Use General Simulation chat for class-wide coordination.</li>
          <li>Use your sector chat for your role category: <?= htmlspecialchars($sector) ?>.</li>
          <li>Use private messages for direct questions to classmates, teacher/admin, or red team.</li>
          <li>Keep chat concise and operational.</li>
        </ul>
      </article>
      <article class="dashboard-panel">
        <h2>4. Submit Reports</h2>
        <ul>
          <li>Select the correct deadline window when submitting.</li>
          <li>Name roles you collaborated with.</li>
          <li>Use evidence from news, injects, chat, and the map.</li>
          <li>Use Draft while working, then Submit when ready for review.</li>
          <li>Watch My Reports for under review, needs revision, accepted, rejected, or finalized status.</li>
        </ul>
      </article>
      <article class="dashboard-panel">
        <h2>5. Respond to Feedback</h2>
        <ul>
          <li>If red team requests revision, edit your report and resubmit.</li>
          <li>Your previous versions are preserved for review.</li>
          <li>Notifications will point you to important updates.</li>
        </ul>
      </article>
      <article class="dashboard-panel">
        <h2>6. Finish With Reflection</h2>
        <ul>
          <li>At the end, write what you noticed.</li>
          <li>Identify which evidence shaped your decisions.</li>
          <li>Explain what you would do differently next time.</li>
        </ul>
      </article>
    </section>
  </main>
</body>
</html>
