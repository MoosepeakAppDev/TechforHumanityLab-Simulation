<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

function controlDay($value): int {
    return max(1, min(5, (int)$value));
}

function controlCount(PDO $pdo, string $sql, array $params = []): int {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function controlRows(PDO $pdo, string $sql, array $params = []): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

$message = '';
$messageClass = 'success';
$currentDay = getCurrentSimulationDay($pdo);
$currentState = getSimulationState($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = (string)($_POST['action'] ?? '');
    $nextDay = $currentDay;
    $nextState = $currentState;
    $notify = true;

    if ($action === 'set_day_state') {
        $nextDay = controlDay($_POST['current_day'] ?? $currentDay);
        $requestedState = (string)($_POST['simulation_state'] ?? $currentState);
        if (array_key_exists($requestedState, simulationStates())) {
            $nextState = $requestedState;
        }
    } elseif ($action === 'start') {
        $nextState = 'active';
        $nextDay = max(1, $currentDay);
    } elseif ($action === 'pause') {
        $nextState = 'paused';
    } elseif ($action === 'resume') {
        $nextState = 'active';
    } elseif ($action === 'complete') {
        $nextState = 'complete';
    } elseif ($action === 'advance_day') {
        $nextDay = min(5, $currentDay + 1);
        $nextState = 'active';
    } elseif ($action === 'feature_flags') {
        $enabled = !empty($_POST['feature_collaborative_editing']) ? '1' : '0';
        setSimulationSetting($pdo, 'feature_collaborative_editing', $enabled);
        logActivity($pdo, 'feature_flag_changed', 'Collaborative report editing ' . ($enabled === '1' ? 'enabled' : 'disabled'), null, $user, 'public/simulation_control.php');
        $message = 'Feature settings saved.';
        $notify = false;
    } else {
        $message = 'Please choose a valid control action.';
        $messageClass = 'error';
        $notify = false;
    }

    if ($notify) {
        $stateChanged = $nextState !== $currentState;
        $dayChanged = $nextDay !== $currentDay;
        setSimulationSetting($pdo, 'current_day', (string)$nextDay);
        setSimulationSetting($pdo, 'simulation_state', $nextState);
        generateMapIntensityKml($pdo);

        if ($dayChanged) {
            $releasedNews = controlCount($pdo, 'SELECT COUNT(*) FROM news_items WHERE release_day = ?', [$nextDay]);
            $releasedIncidents = controlCount($pdo, 'SELECT COUNT(*) FROM map_injects WHERE release_day = ?', [$nextDay]);
            $description = $releasedNews . ' news article' . ($releasedNews === 1 ? '' : 's') . ' and ' . $releasedIncidents . ' map incident' . ($releasedIncidents === 1 ? '' : 's') . ' are now available for Day ' . $nextDay . '.';
            logActivity($pdo, 'simulation_day_changed', 'Simulation advanced to Day ' . $nextDay, $description, $user, 'public/simulation_control.php');
            addTimelineEvent($pdo, 'Day ' . $nextDay . ' content released', $description);
            notifyAllUsers($pdo, 'New Day ' . $nextDay . ' content released', $description, 'public/news.php', (int)$user['id']);
        }

        if ($stateChanged) {
            $stateLabel = simulationStateLabel($nextState);
            logActivity($pdo, 'simulation_state_changed', 'Simulation state changed to ' . $stateLabel, null, $user, 'public/simulation_control.php');
            notifyAllUsers($pdo, 'Simulation state changed', 'The simulation is now ' . $stateLabel . '.', 'public/news.php', (int)$user['id']);
        }

        if ($nextState === 'active' && ($dayChanged || $stateChanged)) {
            sendDailySubmissionReminders($pdo, $nextDay);
        }

        $currentDay = $nextDay;
        $currentState = $nextState;
        $message = 'Control Center updated.';
    }
}

$todayNews = controlRows($pdo, 'SELECT headline, release_day, source_date FROM news_items WHERE release_day = ? ORDER BY COALESCE(source_date, DATE(published_at)) ASC, headline ASC LIMIT 8', [$currentDay]);
$todayIncidents = controlRows($pdo, 'SELECT title, location, release_day, created_at FROM map_injects WHERE release_day = ? ORDER BY created_at ASC LIMIT 8', [$currentDay]);
$nextDay = min(5, $currentDay + 1);
$nextNews = controlRows($pdo, 'SELECT headline, release_day, source_date FROM news_items WHERE release_day = ? ORDER BY COALESCE(source_date, DATE(published_at)) ASC, headline ASC LIMIT 8', [$nextDay]);
$nextIncidents = controlRows($pdo, 'SELECT title, location, release_day, created_at FROM map_injects WHERE release_day = ? ORDER BY created_at ASC LIMIT 8', [$nextDay]);
$days = [];
for ($day = 1; $day <= 5; $day++) {
    $days[] = [
        'day' => $day,
        'news' => controlCount($pdo, 'SELECT COUNT(*) FROM news_items WHERE release_day = ?', [$day]),
        'injects' => controlCount($pdo, 'SELECT COUNT(*) FROM map_injects WHERE release_day = ?', [$day]),
        'deadlines' => controlCount($pdo, 'SELECT COUNT(*) FROM submission_deadlines WHERE is_active = 1 AND due_day = ?', [$day]),
        'reports' => controlCount($pdo, 'SELECT COUNT(*) FROM reports WHERE report_day = ? AND status <> "draft"', [$day]),
        'pending_reviews' => controlCount($pdo, 'SELECT COUNT(*) FROM reports WHERE report_day = ? AND status IN ("submitted", "under_review")', [$day]),
    ];
}
$globalCounts = [
    'active_students' => controlCount($pdo, 'SELECT COUNT(*) FROM users WHERE role = "student" AND is_suspended = 0'),
    'reports_needing_review' => controlCount($pdo, 'SELECT COUNT(*) FROM reports WHERE status IN ("submitted", "under_review")'),
    'needs_revision' => controlCount($pdo, 'SELECT COUNT(*) FROM reports WHERE status = "needs_revision"'),
    'queued_news' => controlCount($pdo, 'SELECT COUNT(*) FROM news_items WHERE release_day > ?', [$currentDay]),
    'queued_injects' => controlCount($pdo, 'SELECT COUNT(*) FROM map_injects WHERE release_day > ?', [$currentDay]),
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Scenario Day Control Center</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css?v=' . filemtime(__DIR__ . '/../assets/styles.css'))) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Scenario Day Control Center</h1>
      <p><?= htmlspecialchars(simulationStateLabel($currentState)) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>

    <section class="dashboard-grid control-overview-grid">
      <article class="metric-card"><span>Current State</span><strong><?= htmlspecialchars(simulationStateLabel($currentState)) ?></strong><small>student locks follow this state</small></article>
      <article class="metric-card"><span>Current Day</span><strong>Day <?= (int)$currentDay ?></strong><small><?= (int)$globalCounts['queued_news'] ?> news · <?= (int)$globalCounts['queued_injects'] ?> incidents queued</small></article>
      <article class="metric-card"><span>Review Load</span><strong><?= (int)$globalCounts['reports_needing_review'] ?></strong><small><?= (int)$globalCounts['needs_revision'] ?> reports need student revision</small></article>
      <article class="metric-card"><span>Students</span><strong><?= (int)$globalCounts['active_students'] ?></strong><small>active roster accounts</small></article>
    </section>

    <section class="grid">
      <form method="post" class="card">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="set_day_state">
        <h2>Set Day And State</h2>
        <label>Simulation state</label>
        <select name="simulation_state">
          <?php foreach (simulationStates() as $stateValue => $stateLabel): ?>
            <option value="<?= htmlspecialchars($stateValue) ?>" <?= $currentState === $stateValue ? 'selected' : '' ?>><?= htmlspecialchars($stateLabel) ?></option>
          <?php endforeach; ?>
        </select>
        <label>Current day</label>
        <select name="current_day">
          <?php for ($day = 1; $day <= 5; $day++): ?>
            <option value="<?= $day ?>" <?= $currentDay === $day ? 'selected' : '' ?>>Day <?= $day ?></option>
          <?php endfor; ?>
        </select>
        <button type="submit">Apply Control State</button>
      </form>

      <form method="post" class="card">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="feature_flags">
        <h2>Feature Settings</h2>
        <label class="checkbox-row">
          <input type="checkbox" name="feature_collaborative_editing" value="1" <?= collaborativeEditingEnabled($pdo) ? 'checked' : '' ?>>
          <span>Collaborative report editing (beta): tagged collaborators can edit incident reports. Editors see who else is editing, and saves never silently overwrite someone else's newer changes.</span>
        </label>
        <button type="submit">Save Feature Settings</button>
      </form>

      <section class="card">
        <h2>Quick Controls</h2>
        <div class="control-button-grid">
          <?php foreach ([['start', 'Start'], ['pause', 'Pause'], ['resume', 'Resume'], ['advance_day', 'Advance Day'], ['complete', 'Complete']] as $control): ?>
            <form method="post">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="<?= htmlspecialchars($control[0]) ?>">
              <button type="submit" <?= $control[0] === 'advance_day' && $currentDay >= 5 ? 'disabled' : '' ?>><?= htmlspecialchars($control[1]) ?></button>
            </form>
          <?php endforeach; ?>
        </div>
        <p class="form-note">Advancing the day creates a timeline event and notifies participants about newly released content.</p>
      </section>
    </section>

    <section class="grid">
      <article class="card scroll-panel">
        <h2>Day <?= (int)$currentDay ?> Release Preview</h2>
        <h3>News</h3>
        <?php if (!$todayNews): ?><p class="empty-state">No Day <?= (int)$currentDay ?> news scheduled.</p><?php endif; ?>
        <?php foreach ($todayNews as $item): ?><p><strong><?= htmlspecialchars($item['headline']) ?></strong><br><small><?= $item['source_date'] ? htmlspecialchars($item['source_date']) : 'No article date' ?></small></p><?php endforeach; ?>
        <h3>Map Incidents</h3>
        <?php if (!$todayIncidents): ?><p class="empty-state">No Day <?= (int)$currentDay ?> map incidents scheduled.</p><?php endif; ?>
        <?php foreach ($todayIncidents as $item): ?><p><strong><?= htmlspecialchars($item['title']) ?></strong><br><small><?= htmlspecialchars($item['location']) ?></small></p><?php endforeach; ?>
      </article>

      <article class="card scroll-panel">
        <h2>Next Day Preview</h2>
        <h3>Day <?= (int)$nextDay ?> News</h3>
        <?php if (!$nextNews): ?><p class="empty-state">No Day <?= (int)$nextDay ?> news scheduled.</p><?php endif; ?>
        <?php foreach ($nextNews as $item): ?><p><strong><?= htmlspecialchars($item['headline']) ?></strong><br><small><?= $item['source_date'] ? htmlspecialchars($item['source_date']) : 'No article date' ?></small></p><?php endforeach; ?>
        <h3>Day <?= (int)$nextDay ?> Map Incidents</h3>
        <?php if (!$nextIncidents): ?><p class="empty-state">No Day <?= (int)$nextDay ?> map incidents scheduled.</p><?php endif; ?>
        <?php foreach ($nextIncidents as $item): ?><p><strong><?= htmlspecialchars($item['title']) ?></strong><br><small><?= htmlspecialchars($item['location']) ?></small></p><?php endforeach; ?>
      </article>
    </section>

    <section class="card">
      <div class="panel-heading">
        <h2>Day-Specific Checklist</h2>
        <div class="inline-actions">
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/post_news.php')) ?>">News Schedule</a>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/post_inject.php')) ?>">Map Incidents</a>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/report_deadlines.php')) ?>">Deadlines</a>
        </div>
      </div>
      <div class="responsive-table day-checklist-table" role="table" aria-label="Day-specific checklist">
        <span role="columnheader">Day</span>
        <span role="columnheader">News</span>
        <span role="columnheader">Incidents</span>
        <span role="columnheader">Deadlines</span>
        <span role="columnheader">Reports</span>
        <span role="columnheader">Review Queue</span>
        <?php foreach ($days as $day): ?>
          <span role="cell"><strong>Day <?= (int)$day['day'] ?></strong></span>
          <span role="cell"><span class="status-badge <?= $day['news'] > 0 ? 'status-accepted' : 'status-needs_revision' ?>"><?= (int)$day['news'] ?></span></span>
          <span role="cell"><span class="status-badge <?= $day['injects'] > 0 ? 'status-accepted' : 'status-draft' ?>"><?= (int)$day['injects'] ?></span></span>
          <span role="cell"><span class="status-badge <?= $day['deadlines'] > 0 ? 'status-accepted' : 'status-draft' ?>"><?= (int)$day['deadlines'] ?></span></span>
          <span role="cell"><?= (int)$day['reports'] ?></span>
          <span role="cell"><?= (int)$day['pending_reviews'] ?></span>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
