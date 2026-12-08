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
$message = '';
$messageClass = 'success';

function setupCount(PDO $pdo, string $sql, array $params = []): int {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function setupStatusLabel(bool $complete): string {
    return $complete ? 'Ready' : 'Needs setup';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'set_simulation_state') {
        $day = max(1, min(5, (int)($_POST['current_day'] ?? 1)));
        $state = (string)($_POST['simulation_state'] ?? 'not_started');

        if (!array_key_exists($state, simulationStates())) {
            $message = 'Please select a valid simulation state.';
            $messageClass = 'error';
        } else {
            setSimulationSetting($pdo, 'current_day', (string)$day);
            setSimulationSetting($pdo, 'simulation_state', $state);
            logActivity($pdo, 'simulation_state_changed', 'Setup wizard updated simulation state', simulationStateLabel($state) . ' · Day ' . $day, $user, 'public/setup_wizard.php');
            $message = 'Simulation day and state updated.';
        }
    }
}

$currentDay = getCurrentSimulationDay($pdo);
$currentState = getSimulationState($pdo);
$stateLabel = simulationStateLabel($currentState);

$counts = [
    'participants' => setupCount($pdo, "SELECT COUNT(*) FROM users WHERE is_suspended = 0"),
    'students' => setupCount($pdo, "SELECT COUNT(*) FROM users WHERE role = 'student' AND is_suspended = 0"),
    'red_team' => setupCount($pdo, "SELECT COUNT(*) FROM users WHERE role = 'red_team' AND is_suspended = 0"),
    'admins' => setupCount($pdo, "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_suspended = 0"),
    'news' => setupCount($pdo, 'SELECT COUNT(*) FROM news_items'),
    'news_days' => setupCount($pdo, 'SELECT COUNT(DISTINCT release_day) FROM news_items'),
    'injects' => setupCount($pdo, 'SELECT COUNT(*) FROM map_injects'),
    'inject_days' => setupCount($pdo, 'SELECT COUNT(DISTINCT release_day) FROM map_injects'),
    'deadlines' => setupCount($pdo, 'SELECT COUNT(*) FROM submission_deadlines WHERE is_active = 1'),
    'criteria' => setupCount($pdo, 'SELECT COUNT(*) FROM rubric_criteria WHERE is_active = 1'),
];

$uploadDirs = [
    dirname(__DIR__) . '/assets/uploads/map-injects',
    dirname(__DIR__) . '/assets/uploads/media-library',
    dirname(__DIR__) . '/assets/uploads/profile-pictures',
];
$uploadReady = true;
foreach ($uploadDirs as $dir) {
    if (!is_dir($dir) || !is_writable($dir)) {
        $uploadReady = false;
        break;
    }
}

$steps = [
    [
        'label' => 'Upload roster',
        'description' => 'Import or manually add participants, red team members, and administrators.',
        'complete' => $counts['students'] > 0 && $counts['admins'] > 0,
        'detail' => $counts['participants'] . ' active accounts · ' . $counts['students'] . ' students · ' . $counts['red_team'] . ' red team · ' . $counts['admins'] . ' admins',
        'primary_label' => 'Manage Roles',
        'primary_url' => appUrl('public/manage_roles.php'),
        'secondary_label' => 'Download Template',
        'secondary_url' => appUrl('public/manage_roles.php?download=class_template'),
    ],
    [
        'label' => 'Set simulation days/state',
        'description' => 'Choose the current simulation day and state before releasing classroom activity.',
        'complete' => array_key_exists($currentState, simulationStates()),
        'detail' => $stateLabel . ' · Day ' . $currentDay,
        'primary_label' => 'Control Center',
        'primary_url' => appUrl('public/simulation_control.php'),
    ],
    [
        'label' => 'Add news schedule',
        'description' => 'Load the framing articles and assign release days across the exercise.',
        'complete' => $counts['news'] > 0,
        'detail' => $counts['news'] . ' articles · ' . $counts['news_days'] . ' release day' . ($counts['news_days'] === 1 ? '' : 's'),
        'primary_label' => 'Manage News',
        'primary_url' => appUrl('public/post_news.php'),
        'secondary_label' => 'Download Template',
        'secondary_url' => appUrl('public/post_news.php?download=template'),
    ],
    [
        'label' => 'Add map injects',
        'description' => 'Create geolocated incidents with titles, descriptions, images, and release days.',
        'complete' => $counts['injects'] > 0,
        'detail' => $counts['injects'] . ' injects · ' . $counts['inject_days'] . ' release day' . ($counts['inject_days'] === 1 ? '' : 's'),
        'primary_label' => 'Manage Injects',
        'primary_url' => appUrl('public/post_inject.php'),
        'secondary_label' => 'Download Template',
        'secondary_url' => appUrl('public/post_inject.php?download=template'),
    ],
    [
        'label' => 'Configure deadlines',
        'description' => 'Set day-specific submission windows and due times for reports.',
        'complete' => $counts['deadlines'] > 0,
        'detail' => $counts['deadlines'] . ' active deadline' . ($counts['deadlines'] === 1 ? '' : 's'),
        'primary_label' => 'Report Deadlines',
        'primary_url' => appUrl('public/report_deadlines.php'),
    ],
    [
        'label' => 'Review rubric',
        'description' => 'Confirm scoring criteria, point ranges, weights, and display order.',
        'complete' => $counts['criteria'] > 0,
        'detail' => $counts['criteria'] . ' active ' . ($counts['criteria'] === 1 ? 'criterion' : 'criteria'),
        'primary_label' => 'Rubric Config',
        'primary_url' => appUrl('public/rubric_config.php'),
    ],
    [
        'label' => 'Run preflight check',
        'description' => 'Validate uploads, backups, roles, classroom devices, map behavior, and reset readiness.',
        'complete' => $uploadReady && class_exists('ZipArchive'),
        'detail' => ($uploadReady ? 'Uploads writable' : 'Check upload folders') . ' · ZipArchive ' . (class_exists('ZipArchive') ? 'enabled' : 'missing'),
        'primary_label' => 'Preflight Checklist',
        'primary_url' => appUrl('public/preflight_checklist.php'),
        'secondary_label' => 'Deployment Validation',
        'secondary_url' => appUrl('public/deployment_validation.php'),
    ],
];

$completeSteps = count(array_filter($steps, static fn($step) => !empty($step['complete'])));
$totalSteps = count($steps);
$percent = $totalSteps > 0 ? (int)round(($completeSteps / $totalSteps) * 100) : 0;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Setup Wizard</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Setup Wizard</h1>
      <p><?= htmlspecialchars($stateLabel) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>

    <section class="dashboard-hero setup-hero">
      <div>
        <h2>New Exercise Setup</h2>
        <p>Work through the setup steps before opening the exercise to students.</p>
      </div>
      <div class="setup-progress" aria-label="Setup progress">
        <strong><?= (int)$percent ?>%</strong>
        <small><?= (int)$completeSteps ?> of <?= (int)$totalSteps ?> ready</small>
      </div>
    </section>

    <section class="dashboard-panel">
      <div class="panel-heading">
        <h2>Simulation State</h2>
        <a href="<?= htmlspecialchars(appUrl('public/simulation_control.php')) ?>">Full Control</a>
      </div>
      <form method="post" class="setup-inline-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="set_simulation_state">
        <label>Current day</label>
        <input type="number" name="current_day" min="1" max="5" value="<?= (int)$currentDay ?>">
        <label>State</label>
        <select name="simulation_state">
          <?php foreach (simulationStates() as $state => $label): ?>
            <option value="<?= htmlspecialchars($state) ?>" <?= $currentState === $state ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit">Save State</button>
      </form>
    </section>

    <section class="setup-step-list">
      <?php foreach ($steps as $index => $step): ?>
        <article class="dashboard-panel setup-step <?= $step['complete'] ? 'setup-step-ready' : 'setup-step-needed' ?>">
          <div class="setup-step-number"><?= (int)$index + 1 ?></div>
          <div class="setup-step-body">
            <div class="panel-heading">
              <div>
                <h2><?= htmlspecialchars($step['label']) ?></h2>
                <p class="form-note"><?= htmlspecialchars($step['description']) ?></p>
              </div>
              <span class="status-pill <?= $step['complete'] ? 'status-ready' : 'status-needed' ?>"><?= htmlspecialchars(setupStatusLabel((bool)$step['complete'])) ?></span>
            </div>
            <p><?= htmlspecialchars($step['detail']) ?></p>
            <div class="inline-actions">
              <a class="button-link" href="<?= htmlspecialchars($step['primary_url']) ?>"><?= htmlspecialchars($step['primary_label']) ?></a>
              <?php if (!empty($step['secondary_url'])): ?>
                <a class="button-link secondary-link" href="<?= htmlspecialchars($step['secondary_url']) ?>"><?= htmlspecialchars($step['secondary_label']) ?></a>
              <?php endif; ?>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  </main>
</body>
</html>
