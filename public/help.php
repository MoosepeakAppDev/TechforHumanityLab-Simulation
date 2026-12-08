<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Platform Help</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Platform Help</h1>
      <p>User manual and quick-reference guide</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>

  <main class="container">
    <section class="panel-map">
      <div class="panel-copy">
        <h2>Welcome to the simulation platform</h2>
        <p>This help center summarizes how students, instructors, and incident managers use the system from login to role-based coordination.</p>
      </div>
      <div class="panel-badges">
        <span>Quick Start</span>
        <span>Role Guide</span>
        <span>PDF Manual</span>
      </div>
    </section>

    <section class="card">
      <h2>Download the full manual</h2>
      <p>Use the PDF version for offline reference or to share with students and partners.</p>
      <p><a href="<?= htmlspecialchars(appUrl('docs/user-manual.pdf')) ?>" download>Download user manual PDF</a></p>
    </section>

    <section class="grid">
      <article class="card command-card">
        <h3>Student Quick Start</h3>
        <p>One-page guide for login, dashboard, chat, reports, feedback, and reflection.</p>
        <p><a href="<?= htmlspecialchars(appUrl('public/student_quickstart.php')) ?>">Open student guide</a></p>
      </article>
      <?php if (($user['role'] ?? '') === 'admin'): ?>
        <article class="card command-card">
          <h3>Preflight Checklist</h3>
          <p>End-to-end rehearsal checklist for setup, live play, review, export, reset, and restore.</p>
          <p><a href="<?= htmlspecialchars(appUrl('public/preflight_checklist.php')) ?>">Open preflight</a></p>
        </article>
        <article class="card command-card">
          <h3>Deployment Validation</h3>
          <p>Server readiness checklist for PHP, MySQL, uploads, HTTPS, sessions, CSVs, and backups.</p>
          <p><a href="<?= htmlspecialchars(appUrl('public/deployment_validation.php')) ?>">Open validation</a></p>
        </article>
      <?php endif; ?>
      <?php if (in_array(($user['role'] ?? ''), ['admin', 'red_team'], true)): ?>
        <article class="card command-card">
          <h3>Instructor Runbook</h3>
          <p>Before-class, live-control, red-team, debrief, and after-class operating guide.</p>
          <p><a href="<?= htmlspecialchars(appUrl('public/instructor_runbook.php')) ?>">Open runbook</a></p>
        </article>
      <?php endif; ?>
    </section>

    <section class="grid">
      <article class="card command-card">
        <h3>1. Getting started</h3>
        <ul>
          <li>Register or sign in with your assigned account.</li>
          <li>Complete your profile so the roster reflects your role.</li>
          <li>Open the dashboard to see your current mission priorities.</li>
        </ul>
      </article>

      <article class="card command-card">
        <h3>2. Core workflow</h3>
        <ul>
          <li>Review the briefing for scenario context.</li>
          <li>Monitor live injects, news, and map updates.</li>
          <li>Submit reports and track feedback from the review team.</li>
        </ul>
      </article>

      <article class="card command-card">
        <h3>3. Collaboration tools</h3>
        <ul>
          <li>Use the operational chat for rapid coordination.</li>
          <li>Track timeline events and status board updates.</li>
          <li>Access the roster and notifications to stay aligned.</li>
        </ul>
      </article>
    </section>

    <section class="card">
      <h2>Faculty and instructor version</h2>
      <p>Instructors should use the platform to frame the scenario, moderate the exercise, and evaluate student performance.</p>
      <ul>
        <li>Set expectations from the briefing and keep inject pacing consistent.</li>
        <li>Use the admin tools to monitor participation, roles, and report quality.</li>
        <li>Review student submissions, provide feedback, and guide red-team evaluation.</li>
        <li>Use the timeline and status board to maintain a shared operating picture.</li>
      </ul>
    </section>

    <section class="card">
      <h2>Student role-by-role guide</h2>
      <ul>
        <li><strong>Incident command:</strong> Coordinate priorities, review status updates, and confirm key decisions.</li>
        <li><strong>Operations staff:</strong> Monitor maps, timeline changes, and incident conditions.</li>
        <li><strong>Planning and intelligence:</strong> Analyze injects, summarize significance, and prepare written updates.</li>
        <li><strong>Logistics and support:</strong> Track resources, communication needs, and coordination requests.</li>
        <li><strong>Public information:</strong> Draft clear, factual updates for the team and stakeholders.</li>
        <li><strong>Red team:</strong> Introduce pressure, challenge assumptions, and evaluate the response.</li>
      </ul>
    </section>

    <section class="card">
      <h2>Feature guide</h2>
      <ol>
        <li><strong>Dashboard:</strong> Start here for the current mission overview and links to key tools.</li>
        <li><strong>Briefing:</strong> Read the scenario background, objectives, and expectations.</li>
        <li><strong>Reports:</strong> Submit updates, review submissions, and provide feedback.</li>
        <li><strong>Chat:</strong> Exchange live operational messages with your team.</li>
        <li><strong>News and map incidents:</strong> Track changing conditions and geospatial developments.</li>
        <li><strong>Timeline and status board:</strong> Follow the sequence of events and current readiness.</li>
        <li><strong>Admin tools:</strong> Manage roles, view the administrative dashboard, and oversee simulation activity.</li>
      </ol>
    </section>

    <section class="card">
      <h2>Reference library</h2>
      <p>Use these official resources to reinforce incident management concepts and align the exercise with recognized frameworks.</p>
      <ul>
        <li><strong>DHS NIMS resources:</strong> <a href="https://www.fema.gov/emergency-managers/national-preparedness/frameworks/national-incident-management-system" target="_blank" rel="noopener">FEMA / NIMS overview</a></li>
        <li><strong>CIMS reference material:</strong> <a href="https://www.caloes.ca.gov/office-of-the-director/caloes-publications/" target="_blank" rel="noopener">California Office of Emergency Services publications</a></li>
        <li><strong>Practice note:</strong> Compare the platform’s workflow to NIMS principles such as common terminology, modular organization, and unified command.</li>
      </ul>
    </section>

    <section class="card">
      <h2>Best practices</h2>
      <ul>
        <li>Check the briefing before each exercise update.</li>
        <li>Keep reports concise, factual, and time-stamped.</li>
        <li>Use the chat for short coordination notes and reserve reports for formal submissions.</li>
        <li>Review notifications and roster updates regularly during live play.</li>
      </ul>
    </section>
  </main>
</body>
</html>
