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

if (!ALLOW_DEMO_SEED) {
  http_response_code(404);
  exit('Not found.');
}

function demoUser(PDO $pdo, string $name, string $email, string $role, string $position): int {
    $hash = password_hash('gohokies', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position, force_password_change, is_suspended) VALUES (?, ?, ?, ?, ?, 1, 0) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), role = VALUES(role), position = VALUES(position), force_password_change = 1, is_suspended = 0');
    $stmt->execute([$name, $email, $hash, $role, $position]);
    $idStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $idStmt->execute([$email]);
    return (int)$idStmt->fetchColumn();
}

function demoInsert(PDO $pdo, string $sql, array $params): int {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$pdo->lastInsertId();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    if (empty($_POST['confirm_demo_seed'])) {
        $message = 'Please confirm you want to add demo scenario data.';
        $messageClass = 'error';
    } else {
        try {
            $pdo->beginTransaction();
            setSimulationSetting($pdo, 'current_day', '3');
            setSimulationSetting($pdo, 'simulation_state', 'active');

            $student1 = demoUser($pdo, 'Demo Mayor Student', 'demo.mayor@example.edu', 'student', 'Mayor');
            $student2 = demoUser($pdo, 'Demo Transit Student', 'demo.transit@example.edu', 'student', 'Metro Transit Authority');
            $redTeam = demoUser($pdo, 'Demo Red Team Reviewer', 'demo.redteam@example.edu', 'red_team', 'Red Team 1');

            $deadlineStmt = $pdo->prepare('INSERT INTO submission_deadlines (title, due_day, due_time, is_active) VALUES (?, ?, ?, 1)');
            foreach ([['Day 1 Situation Report', 1, '15:00:00'], ['Day 2 Coordination Update', 2, '15:00:00'], ['Day 3 Operational Decision Memo', 3, '16:00:00'], ['Final Reflection Brief', 5, null]] as $deadline) {
                $deadlineStmt->execute($deadline);
            }

            $newsIds = [];
            $newsRows = [
                ['Coastal storm watch issued', 'A coastal storm watch is issued as heavy rainfall and high winds approach the region.', 1, date('Y-m-d')],
                ['Transit delays begin across the region', 'Regional rail and subway operations report cascading delays as crews prepare for flood conditions.', 2, date('Y-m-d')],
                ['Hospital network requests logistics support', 'Health system leaders request help protecting emergency power, supply chains, and patient transfers.', 3, date('Y-m-d')],
            ];
            $newsStmt = $pdo->prepare('INSERT INTO news_items (headline, body, release_day, source_date) VALUES (?, ?, ?, ?)');
            foreach ($newsRows as $row) {
                $newsStmt->execute($row);
                $newsIds[] = (int)$pdo->lastInsertId();
            }

            $injectIds = [];
            $injectRows = [
                ['Flooding reported near tunnel entrance', 'Water is entering a major commuter tunnel and traffic is being diverted.', 'Holland Tunnel, New York, NY', 40.7276, -74.0210, 1],
                ['Power fluctuation at hospital campus', 'A hospital reports generator instability and asks for priority fuel coordination.', 'Bellevue Hospital, New York, NY', 40.7390, -73.9767, 2],
                ['Supply staging area congested', 'Private-sector deliveries and state assets are competing for limited staging space.', 'Javits Center, New York, NY', 40.7570, -74.0026, 3],
            ];
            $injectStmt = $pdo->prepare('INSERT INTO map_injects (title, description, location, latitude, longitude, release_day) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($injectRows as $row) {
                $injectStmt->execute($row);
                $injectIds[] = (int)$pdo->lastInsertId();
            }

            $chatStmt = $pdo->prepare('INSERT INTO chat_messages (sender_name, message, user_id, channel) VALUES (?, ?, ?, ?)');
            $chatStmt->execute(['Demo Mayor Student', 'Local command is prioritizing shelter access and traffic diversion.', $student1, 'local_city']);
            awardPoint($pdo, ['id' => $student1, 'role' => 'student'], 'chat_message', (int)$pdo->lastInsertId());
            $chatStmt->execute(['Demo Transit Student', 'Transit operations need a decision on tunnel closure timing.', $student2, 'state']);
            awardPoint($pdo, ['id' => $student2, 'role' => 'student'], 'chat_message', (int)$pdo->lastInsertId());
            $chatStmt->execute(['Demo Red Team Reviewer', 'Red team is watching whether reports cite the new hospital and tunnel injects.', $redTeam, 'red_team_ops']);
            awardPoint($pdo, ['id' => $redTeam, 'role' => 'red_team'], 'chat_message', (int)$pdo->lastInsertId());
            bumpChangeScopes(['g']);

            $reportId = demoInsert($pdo, 'INSERT INTO reports (title, body, status, user_id, submitted_by_name, collaborated_roles, submitter_role, submitter_position, submitter_sector, report_day) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                'Day 3 Coordination Memo',
                'Local and transit roles recommend closing the affected tunnel approach, prioritizing hospital generator fuel, and opening a joint staging cell at Javits.',
                'needs_revision',
                $student1,
                'Demo Mayor Student',
                'Metro Transit Authority; CEO of NYC Health + Hospitals',
                'Student',
                'Mayor',
                'Local / City',
                3,
            ]);
            awardPoint($pdo, ['id' => $student1, 'role' => 'student'], 'report_submitted', $reportId);
            syncReportEvidenceLinks($pdo, $reportId, array_slice($newsIds, 0, 3), array_slice($injectIds, 0, 3));
            $feedbackStmt = $pdo->prepare('INSERT INTO report_feedback (report_id, reviewer_name, feedback) VALUES (?, ?, ?)');
            $feedbackStmt->execute([$reportId, 'Demo Red Team Reviewer', 'Good operational direction. Please add a clearer explanation of what evidence supports the hospital fuel priority.']);
            $rubricStmt = $pdo->prepare('INSERT INTO report_rubric_scores (report_id, reviewer_id, reviewer_name, accuracy, timeliness, collaboration, clarity, evidence_use, comments) VALUES (?, ?, ?, 4, 4, 5, 4, 3, ?)');
            $rubricStmt->execute([$reportId, $redTeam, 'Demo Red Team Reviewer', 'Strong collaboration; evidence linkage can improve.']);

            $reflectionStmt = $pdo->prepare('INSERT INTO student_reflections (user_id, student_name, noticed, information_used, would_do_differently, self_assessment) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE noticed = VALUES(noticed), information_used = VALUES(information_used), would_do_differently = VALUES(would_do_differently), self_assessment = VALUES(self_assessment), updated_at = NOW()');
            $reflectionStmt->execute([$student2, 'Demo Transit Student', 'The scenario changed quickly once infrastructure and health-sector impacts overlapped.', 'News, tunnel inject, hospital inject, and sector chat.', 'Ask for federal support earlier.', 'Participated actively in coordination.']);

            addTimelineEvent($pdo, 'Demo scenario seeded', 'Sample users, news, injects, report, chat, feedback, and reflection were added for testing.');
            logActivity($pdo, 'demo_seeded', 'Demo scenario data loaded', 'Sample exercise data added by ' . $user['full_name'], $user, 'public/demo_seed.php');
            $pdo->commit();
            $message = 'Demo scenario data loaded. Demo user password is gohokies.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = $e->getMessage();
            $messageClass = 'error';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Demo Scenario Seed</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Demo Scenario Seed</h1><p>Load sample data for rehearsal and training</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="card">
      <h2>Seed Sample Exercise</h2>
      <p class="form-note">This adds demo users, news, injects, chat messages, one linked report, feedback, a rubric score, and a reflection. It does not delete existing class data.</p>
      <form method="post">
        <?= csrfField() ?>
        <label class="checkbox-row">
          <input type="checkbox" name="confirm_demo_seed" value="1" required>
          <span>I understand this will add demo data to the current platform.</span>
        </label>
        <button type="submit">Load Demo Scenario</button>
      </form>
    </section>
  </main>
</body>
</html>
