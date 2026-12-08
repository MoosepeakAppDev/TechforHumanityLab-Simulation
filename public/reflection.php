<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
// Students and red team members both write daily reflections; no agency or
// sector role is needed.
$user = $auth->requireRole(['student', 'red_team']);
$isRedTeam = ($user['role'] ?? '') === 'red_team';
$message = '';
$messageClass = 'success';
$lockMessage = simulationWriteLockMessage($pdo, $user, 'reflection');

$currentDay = getCurrentSimulationDay($pdo);
$requestedDay = (int)($_POST['reflection_day'] ?? $_GET['day'] ?? $currentDay);
if ($requestedDay !== $currentDay) {
    $lockMessage = 'Daily reflections are only available on the simulation day for which they are due.';
    http_response_code(403);
}
$reflection = $requestedDay === $currentDay ? dailyReflectionForDay($pdo, (int)$user['id'], $currentDay) : null;
$response = (string)($reflection['noticed'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $response = trim($_POST['response'] ?? '');
    if ($lockMessage !== null) {
        $message = $lockMessage;
        $messageClass = 'error';
    } elseif ($response === '') {
        $message = 'Please respond to today’s reflection prompt.';
        $messageClass = 'error';
    } else {
        $stmt = $pdo->prepare("INSERT INTO student_reflections (user_id, student_name, reflection_day, noticed, information_used, would_do_differently) VALUES (?, ?, ?, ?, '', '') ON DUPLICATE KEY UPDATE noticed = VALUES(noticed), updated_at = NOW()");
        $stmt->execute([(int)$user['id'], $user['full_name'], $currentDay, $response]);
        clearAutosaveDraft($pdo, (int)$user['id'], 'reflection:day:' . $currentDay);
        recordStudentTaskEvent($pdo, $user, 'reflection_submitted', $currentDay);
        logActivity($pdo, 'student_reflection_submitted', 'Day ' . $currentDay . ' reflection submitted: ' . $user['full_name'], null, $user, 'public/reflection.php');
        $message = 'Day ' . $currentDay . ' reflection saved.';
    }
}

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Daily Reflection</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div><h1>Daily Reflection</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <?php if ($message && $message !== $lockMessage): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php else: ?>
    <form method="post" class="card" data-submit-once<?= autosaveFormAttributes($pdo, $user, 'reflection:day:' . (int)$currentDay) ?>>
      <?= csrfField() ?>
      <input type="hidden" name="reflection_day" value="<?= (int)$currentDay ?>">
      <h2>Day <?= (int)$currentDay ?> Reflection</h2>
      <label for="daily-response"><?= htmlspecialchars(dailyReflectionPrompt()) ?></label>
      <?php if ($isRedTeam): ?><p class="form-note">Red team: your review and challenge work is your role today — reflect on the reports you reviewed, the feedback you gave, and the pressure you applied to the response.</p><?php endif; ?>
      <textarea id="daily-response" name="response" rows="8" required><?= htmlspecialchars($response) ?></textarea>
      <?= autosaveStatusHtml() ?>
      <button type="submit">Save Reflection</button>
    </form>
    <?php endif; ?>
  </main>
</body>
</html>
