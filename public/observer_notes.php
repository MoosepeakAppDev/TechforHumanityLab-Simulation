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
$targetTypes = [
    'general' => 'General',
    'student' => 'Student',
    'report' => 'Report',
    'inject' => 'Map Inject',
    'day' => 'Simulation Day',
];
$prefillType = $_GET['target_type'] ?? 'general';
$prefillType = array_key_exists($prefillType, $targetTypes) ? $prefillType : 'general';
$prefillTargetId = (int)($_GET['target_id'] ?? 0);
$prefillDay = (int)($_GET['simulation_day'] ?? getCurrentSimulationDay($pdo));

function noteTargetLabel(PDO $pdo, string $type, ?int $targetId, ?int $day): string {
    if ($type === 'student' && $targetId) {
        $stmt = $pdo->prepare('SELECT full_name FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        return (string)($stmt->fetchColumn() ?: 'Student #' . $targetId);
    }
    if ($type === 'report' && $targetId) {
        $stmt = $pdo->prepare('SELECT title FROM reports WHERE id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        return (string)($stmt->fetchColumn() ?: 'Report #' . $targetId);
    }
    if ($type === 'inject' && $targetId) {
        $stmt = $pdo->prepare('SELECT title FROM map_injects WHERE id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        return (string)($stmt->fetchColumn() ?: 'Inject #' . $targetId);
    }
    if ($type === 'day' && $day) {
        return 'Simulation Day ' . $day;
    }
    return 'General';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? 'save';

    if ($action === 'delete') {
        $noteId = (int)($_POST['note_id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM observer_notes WHERE id = ?');
        $stmt->execute([$noteId]);
        $message = 'Observer note deleted.';
    } else {
        $targetType = $_POST['target_type'] ?? 'general';
        $targetType = array_key_exists($targetType, $targetTypes) ? $targetType : 'general';
        $targetId = (int)($_POST[$targetType . '_id'] ?? 0);
        $day = (int)($_POST['simulation_day'] ?? 0);
        $note = trim($_POST['note'] ?? '');
        if ($note === '') {
            $message = 'Please enter an observer note.';
            $messageClass = 'error';
        } else {
            $targetIdValue = in_array($targetType, ['student', 'report', 'inject'], true) && $targetId > 0 ? $targetId : null;
            $dayValue = $targetType === 'day' ? max(1, min(5, $day ?: getCurrentSimulationDay($pdo))) : null;
            $targetLabel = noteTargetLabel($pdo, $targetType, $targetIdValue, $dayValue);
            $stmt = $pdo->prepare('INSERT INTO observer_notes (target_type, target_id, target_label, simulation_day, note, created_by_user_id, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$targetType, $targetIdValue, $targetLabel, $dayValue, $note, (int)$user['id'], $user['full_name']]);
            logActivity($pdo, 'observer_note_added', 'Instructor observer note added: ' . $targetLabel, null, $user, 'public/observer_notes.php');
            $message = 'Observer note saved.';
        }
    }
}

$students = $pdo->query("SELECT id, full_name, position FROM users WHERE role = 'student' AND is_suspended = 0 ORDER BY full_name ASC")->fetchAll();
$reports = $pdo->query('SELECT id, title, submitted_by_name FROM reports ORDER BY created_at DESC LIMIT 100')->fetchAll();
$injects = $pdo->query('SELECT id, title, release_day FROM map_injects ORDER BY release_day DESC, created_at DESC LIMIT 100')->fetchAll();
$notes = $pdo->query('SELECT * FROM observer_notes ORDER BY created_at DESC LIMIT 200')->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Observer Notes</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Observer Notes</h1>
      <p>Private instructor notes for debrief and grading</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <div class="panel-heading">
          <h2>Add Note</h2>
        </div>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save">
          <label>Attach to</label>
          <select name="target_type" id="note-target-type">
            <?php foreach ($targetTypes as $type => $label): ?>
              <option value="<?= htmlspecialchars($type) ?>" <?= $prefillType === $type ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
            <?php endforeach; ?>
          </select>
          <label class="note-target note-target-student">Student</label>
          <select class="note-target note-target-student" name="student_id">
            <?php foreach ($students as $student): ?>
              <option value="<?= (int)$student['id'] ?>" <?= $prefillType === 'student' && $prefillTargetId === (int)$student['id'] ? 'selected' : '' ?>><?= htmlspecialchars($student['full_name']) ?><?= !empty($student['position']) ? ' · ' . htmlspecialchars($student['position']) : '' ?></option>
            <?php endforeach; ?>
          </select>
          <label class="note-target note-target-report">Report</label>
          <select class="note-target note-target-report" name="report_id">
            <?php foreach ($reports as $report): ?>
              <option value="<?= (int)$report['id'] ?>" <?= $prefillType === 'report' && $prefillTargetId === (int)$report['id'] ? 'selected' : '' ?>><?= htmlspecialchars($report['title']) ?><?= !empty($report['submitted_by_name']) ? ' · ' . htmlspecialchars($report['submitted_by_name']) : '' ?></option>
            <?php endforeach; ?>
          </select>
          <label class="note-target note-target-inject">Map Inject</label>
          <select class="note-target note-target-inject" name="inject_id">
            <?php foreach ($injects as $inject): ?>
              <option value="<?= (int)$inject['id'] ?>" <?= $prefillType === 'inject' && $prefillTargetId === (int)$inject['id'] ? 'selected' : '' ?>><?= htmlspecialchars($inject['title']) ?> · Day <?= (int)$inject['release_day'] ?></option>
            <?php endforeach; ?>
          </select>
          <label class="note-target note-target-day">Simulation Day</label>
          <input class="note-target note-target-day" type="number" name="simulation_day" min="1" max="5" value="<?= (int)$prefillDay ?>">
          <label>Note</label>
          <textarea name="note" rows="6" required></textarea>
          <button type="submit">Save Note</button>
        </form>
      </article>

      <article class="dashboard-panel panel-wide">
        <div class="panel-heading">
          <h2>Recent Notes</h2>
        </div>
        <div class="feed-list scroll-feed">
          <?php if (!$notes): ?><p class="empty-state">No observer notes yet.</p><?php endif; ?>
          <?php foreach ($notes as $note): ?>
            <div class="feed-item">
              <strong><?= htmlspecialchars($targetTypes[$note['target_type']] ?? $note['target_type']) ?> · <?= htmlspecialchars($note['target_label'] ?: 'General') ?></strong>
              <p><?= nl2br(htmlspecialchars($note['note'])) ?></p>
              <small><?= htmlspecialchars($note['created_at']) ?><?= !empty($note['created_by_name']) ? ' by ' . htmlspecialchars($note['created_by_name']) : '' ?></small>
              <form method="post" class="inline-form compact-inline-form" onsubmit="return confirm('Delete this observer note?');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="note_id" value="<?= (int)$note['id'] ?>">
                <button type="submit">Delete</button>
              </form>
            </div>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
  <script>
    const targetType = document.getElementById('note-target-type');
    const syncNoteTargets = () => {
      const selected = targetType ? targetType.value : 'general';
      document.querySelectorAll('.note-target').forEach((element) => {
        const show = element.classList.contains('note-target-' + selected);
        element.style.display = show ? '' : 'none';
        if ('disabled' in element) {
          element.disabled = !show;
        }
      });
    };
    if (targetType) {
      targetType.addEventListener('change', syncNoteTargets);
      syncNoteTargets();
    }
  </script>
</body>
</html>
