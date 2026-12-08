<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin', 'red_team']);
$isAdmin = ($user['role'] ?? '') === 'admin';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Instructor Runbook</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div>
      <h1>Instructor Runbook</h1>
      <p>Before class, live control, and after-action workflow</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <section class="panel-map">
      <div class="panel-copy">
        <h2>Operating rhythm</h2>
        <p>Use this page as the instructor console script. It keeps setup, live facilitation, and debrief in a predictable order.</p>
      </div>
      <div class="panel-badges">
        <span>Before</span><span>During</span><span>After</span>
      </div>
    </section>

    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <h2>Before Class</h2>
        <ol>
          <li>Open the preflight checklist and deployment validation checklist.</li>
          <li>Confirm the scenario template, class roster, roles, deadlines, rubric, media, news, and injects.</li>
          <li>Set simulation state to Not Started and day to 1.</li>
          <li>Download a full backup CSV.</li>
          <li>Prepare one test student and one red-team account for last-minute checks.</li>
        </ol>
        <?php if ($isAdmin): ?>
          <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/preflight_checklist.php')) ?>">Open Preflight</a></p>
        <?php endif; ?>
      </article>

      <article class="dashboard-panel">
        <h2>Opening Brief</h2>
        <ol>
          <li>Tell students where to find Dashboard, Briefing, News, Map, Chat, Reports, Messages, and Reflection.</li>
          <li>Explain sector channels and when to use general simulation chat.</li>
          <li>Explain report deadlines and the late marker.</li>
          <li>Explain that red team/admin feedback may request revisions.</li>
          <li>Remind students to change default passwords on first login.</li>
        </ol>
        <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/student_quickstart.php')) ?>">Student Quick Start</a></p>
      </article>

      <article class="dashboard-panel">
        <h2>During Exercise</h2>
        <ol>
          <li>Set simulation state to Active when the exercise begins.</li>
          <li>Advance simulation days to release news and injects.</li>
          <li>Monitor Presence, Sector Dashboard, Activity, and Audit Log.</li>
          <li>Use Teacher Broadcast for class-wide announcements.</li>
          <li>Pause the simulation when you need to stop submissions and chat.</li>
        </ol>
        <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/simulation_control.php')) ?>">Control Center</a></p>
      </article>

      <article class="dashboard-panel">
        <h2>Red Team / Review</h2>
        <ol>
          <li>Open the review queue and prioritize submitted/needs revision reports.</li>
          <li>Apply rubric scores and comments consistently.</li>
          <li>Use observer notes for grading or debrief details students should not see.</li>
          <li>Mark accepted reports into the timeline when appropriate.</li>
          <li>Watch sector coordination gaps and unanswered injects.</li>
        </ol>
        <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/red_team_queue.php')) ?>">Red Team Queue</a></p>
      </article>

      <article class="dashboard-panel">
        <h2>End of Exercise</h2>
        <ol>
          <li>Set simulation state to Complete.</li>
          <li>Ask students to submit reflections.</li>
          <li>Open Debrief Dashboard and discuss timeline, reports, injects, chat volume, engagement, and rubric averages.</li>
          <li>Download full debrief CSV and any focused exports you need.</li>
          <li>Save a reusable scenario template if this exercise should be repeated.</li>
        </ol>
        <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/debrief_dashboard.php')) ?>">Debrief Dashboard</a></p>
      </article>

      <article class="dashboard-panel">
        <h2>After Class</h2>
        <ol>
          <li>Download and store the full backup CSV securely.</li>
          <li>Export engagement summary, rubric scores, reports, chat, reflections, and observer notes as needed.</li>
          <li>Review audit log for reset, restore, role, rubric, and report-review actions.</li>
          <li>Reset only after confirming backups are complete.</li>
          <li>Restore or apply the next scenario template for the next class.</li>
        </ol>
        <?php if ($isAdmin): ?>
          <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/backup_restore.php')) ?>">Backup / Restore</a></p>
        <?php endif; ?>
      </article>
    </section>
  </main>
</body>
</html>
