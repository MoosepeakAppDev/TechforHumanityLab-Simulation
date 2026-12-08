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
  <title>Scenario Briefing</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Scenario Briefing</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <article class="card">
      <h2>Exercise Overview</h2>
      <p>This simulation places participants into a multi-agency emergency management environment spanning New York City, New York State, and federal partners. The exercise is designed to test coordination, communications, resource allocation, and decision-making under pressure.</p>
    </article>
    <article class="card">
      <h2>Objectives</h2>
      <ul>
        <li>Coordinate incident information across local, state, and federal partners.</li>
        <li>Submit clear situational reports and resource requests.</li>
        <li>Respond to live injects and changing conditions.</li>
        <li>Maintain operational continuity through collaboration and review.</li>
      </ul>
    </article>
    <article class="card">
      <h2>Current Conditions</h2>
      <p>Participants should assume the scenario is active, with a rapidly evolving environment and increasing pressure on communications, logistics, and public information channels.</p>
    </article>
  </main>
</body>
</html>
