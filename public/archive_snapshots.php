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

function archiveRows(PDO $pdo, string $sql): array {
    return $pdo->query($sql)->fetchAll();
}

function buildArchiveSnapshot(PDO $pdo): array {
    return [
        'archived_at' => date('c'),
        'simulation_state' => getSimulationState($pdo),
        'simulation_state_label' => simulationStateLabel(getSimulationState($pdo)),
        'simulation_day' => getCurrentSimulationDay($pdo),
        'reports' => archiveRows($pdo, 'SELECT * FROM reports ORDER BY created_at ASC'),
        'report_feedback' => archiveRows($pdo, 'SELECT * FROM report_feedback ORDER BY created_at ASC'),
        'report_versions' => archiveRows($pdo, 'SELECT * FROM report_versions ORDER BY report_id ASC, version_number ASC'),
        'report_rubric_scores' => archiveRows($pdo, 'SELECT * FROM report_rubric_scores ORDER BY created_at ASC'),
        'report_rubric_score_items' => archiveRows($pdo, 'SELECT * FROM report_rubric_score_items ORDER BY created_at ASC'),
        'report_news_links' => archiveRows($pdo, 'SELECT rnl.*, ni.headline, ni.release_day FROM report_news_links rnl JOIN news_items ni ON ni.id = rnl.news_id ORDER BY rnl.report_id ASC'),
        'report_inject_links' => archiveRows($pdo, 'SELECT ril.*, mi.title, mi.release_day FROM report_inject_links ril JOIN map_injects mi ON mi.id = ril.inject_id ORDER BY ril.report_id ASC'),
        'news' => archiveRows($pdo, 'SELECT * FROM news_items ORDER BY release_day ASC, published_at ASC'),
        'injects' => archiveRows($pdo, 'SELECT * FROM map_injects ORDER BY release_day ASC, created_at ASC'),
        'chat' => archiveRows($pdo, 'SELECT * FROM chat_messages ORDER BY created_at ASC'),
        'private_messages' => archiveRows($pdo, 'SELECT * FROM private_messages ORDER BY created_at ASC'),
        'timeline' => archiveRows($pdo, 'SELECT * FROM timeline_events ORDER BY created_at ASC'),
        'alerts' => archiveRows($pdo, 'SELECT * FROM instructor_alerts ORDER BY created_at ASC'),
        'rubric_criteria' => archiveRows($pdo, 'SELECT * FROM rubric_criteria ORDER BY display_order ASC, id ASC'),
        'reflections' => archiveRows($pdo, 'SELECT * FROM student_reflections ORDER BY created_at ASC'),
        'observer_notes' => archiveRows($pdo, 'SELECT * FROM observer_notes ORDER BY created_at ASC'),
        'participants' => archiveRows($pdo, 'SELECT id, full_name, email, role, position, bio, location, is_suspended, suspension_reason, created_at FROM users ORDER BY full_name ASC'),
        'engagement' => archiveRows($pdo, 'SELECT pe.*, users.full_name, users.email, users.role, users.position FROM point_events pe LEFT JOIN users ON users.id = pe.user_id ORDER BY pe.created_at ASC'),
    ];
}

$message = '';
$messageClass = 'success';

if (isset($_GET['download'])) {
    $archiveId = (int)$_GET['download'];
    $stmt = $pdo->prepare('SELECT title, snapshot_json, created_at FROM exercise_archives WHERE id = ? LIMIT 1');
    $stmt->execute([$archiveId]);
    $archive = $stmt->fetch();
    if (!$archive) {
        http_response_code(404);
        echo 'Archive not found.';
        exit;
    }
    $filename = 'exercise_archive_' . $archiveId . '_' . date('Ymd_His', strtotime((string)$archive['created_at'])) . '.json';
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    echo $archive['snapshot_json'];
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'create_archive') {
        $title = trim((string)($_POST['title'] ?? ''));
        if ($title === '') {
            $title = 'Exercise Archive ' . date('Y-m-d H:i');
        }
        try {
            $snapshot = buildArchiveSnapshot($pdo);
            $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new RuntimeException('Archive JSON could not be generated.');
            }
            $stmt = $pdo->prepare('INSERT INTO exercise_archives (title, simulation_state, simulation_day, snapshot_json, created_by_user_id, created_by_name) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$title, getSimulationState($pdo), getCurrentSimulationDay($pdo), $json, (int)$user['id'], $user['full_name']]);
            logActivity($pdo, 'exercise_archived', 'Exercise archive created: ' . $title, 'Snapshot captured by ' . $user['full_name'], $user, 'public/archive_snapshots.php');
            $message = 'Archive snapshot created.';
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $messageClass = 'error';
        }
    }
}

$archives = $pdo->query('SELECT id, title, simulation_state, simulation_day, created_by_name, created_at, LENGTH(snapshot_json) AS snapshot_size FROM exercise_archives ORDER BY created_at DESC')->fetchAll();
$currentState = getSimulationState($pdo);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Archive Snapshots</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Archive Snapshots</h1><p>Freeze official exercise records for debrief and grading</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="card">
      <h2>Create Archive Snapshot</h2>
      <p class="form-note">Archives freeze reports, chats, injects, news, alerts, rubric scores, reflections, observer notes, participants, and engagement into a downloadable JSON record.</p>
      <?php if ($currentState !== 'complete'): ?><p class="error">The simulation is currently <?= htmlspecialchars(simulationStateLabel($currentState)) ?>. You can archive now, but the official final archive is best created after marking the exercise Complete.</p><?php endif; ?>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_archive">
        <label>Archive title</label>
        <input type="text" name="title" value="Exercise Archive <?= htmlspecialchars(date('Y-m-d H:i')) ?>">
        <button type="submit">Create Archive Snapshot</button>
      </form>
    </section>
    <section class="card">
      <h2>Saved Archives</h2>
      <div class="feed-list dashboard-scroll-feed">
        <?php if (!$archives): ?><p class="empty-state">No archives have been created yet.</p><?php endif; ?>
        <?php foreach ($archives as $archive): ?>
          <div class="feed-item">
            <strong><?= htmlspecialchars($archive['title']) ?></strong>
            <p><?= htmlspecialchars(simulationStateLabel((string)$archive['simulation_state'])) ?> · Day <?= (int)$archive['simulation_day'] ?> · <?= number_format((int)$archive['snapshot_size'] / 1024, 1) ?> KB</p>
            <small>Created <?= htmlspecialchars($archive['created_at']) ?><?= !empty($archive['created_by_name']) ? ' by ' . htmlspecialchars($archive['created_by_name']) : '' ?></small>
            <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/archive_snapshots.php?download=' . (int)$archive['id'])) ?>">Download JSON</a></p>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
