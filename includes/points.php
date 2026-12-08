<?php
// Points rules in one place. The "How points work" page (public/points.php) is
// generated from this table, so what students read is what the code does.
//
// 'existing' rules are unchanged from before the student-feedback round (only
// login became once per day). 'new' rules were added for scoring fairness and
// are listed in the change summary for instructor approval; set a value to 0
// here to switch one off.

function pointRules(): array {
    return [
        'login' => ['label' => 'Daily check-in', 'points' => 1, 'when' => 'The first time you sign in (or are active) each day.', 'limit' => 'Once per day.', 'status' => 'existing'],
        'report_submitted' => ['label' => 'Report submitted', 'points' => 1, 'when' => 'You submit a new report (incident report or AAR) as its author.', 'limit' => 'Once per report.', 'status' => 'existing'],
        'report_updated' => ['label' => 'Report revised', 'points' => 1, 'when' => 'You save changes that send a report (back) to review.', 'limit' => 'Each time a changed report is submitted; unchanged re-saves earn nothing.', 'status' => 'existing'],
        'report_collaborator' => ['label' => 'Collaborator credit', 'points' => 1, 'when' => 'A report you are tagged on as a collaborator is submitted.', 'limit' => 'Once per report.', 'status' => 'new'],
        'in_person_coordination' => ['label' => 'In-person coordination', 'points' => 1, 'when' => 'The report author logs that you coordinated in person on that report (the author earns it too).', 'limit' => 'Once per report.', 'status' => 'new'],
        'chat_message' => ['label' => 'Chat message', 'points' => 1, 'when' => 'You post in a chat channel or an incident thread.', 'limit' => 'Each message.', 'status' => 'existing'],
        'private_message_sent' => ['label' => 'Direct message', 'points' => 1, 'when' => 'You send a direct message or reply.', 'limit' => 'Each message sent (a group send counts once).', 'status' => 'existing'],
        'news_comment' => ['label' => 'News comment', 'points' => 1, 'when' => 'You comment on a news article.', 'limit' => 'Each comment.', 'status' => 'existing'],
    ];
}

function pointValue(string $eventType): int {
    return (int)(pointRules()[$eventType]['points'] ?? 1);
}

/** Users logged as having coordinated in person on a report. */
function reportCoordination(PDO $pdo, int $reportId): array {
    $stmt = $pdo->prepare('SELECT rc.participant_user_id, rc.note, u.full_name, u.position, u.profile_image_path FROM report_coordination rc JOIN users u ON u.id = rc.participant_user_id WHERE rc.report_id = ? ORDER BY u.full_name');
    $stmt->execute([$reportId]);
    return $stmt->fetchAll();
}

/** Replaces the in-person coordination log for a report (author only). */
function saveReportCoordination(PDO $pdo, int $reportId, array $author, array $participantIds, string $note): void {
    $participantIds = array_values(array_unique(array_filter(array_map('intval', $participantIds), static fn($id) => $id > 0 && $id !== (int)$author['id'])));
    $note = mb_substr(trim($note), 0, 500);
    $pdo->prepare('DELETE FROM report_coordination WHERE report_id = ?')->execute([$reportId]);
    if (!$participantIds) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($participantIds), '?'));
    $valid = $pdo->prepare("SELECT id FROM users WHERE is_suspended = 0 AND role IN ('student', 'red_team') AND id IN ($placeholders)");
    $valid->execute($participantIds);
    $insert = $pdo->prepare('INSERT INTO report_coordination (report_id, participant_user_id, logged_by_user_id, note) VALUES (?, ?, ?, ?)');
    foreach ($valid->fetchAll(PDO::FETCH_COLUMN) as $participantId) {
        $insert->execute([$reportId, (int)$participantId, (int)$author['id'], $note !== '' ? $note : null]);
    }
}

/**
 * Credits everyone who contributed to a submitted report: tagged
 * collaborators and logged in-person coordination (participants and the
 * author). Each award is keyed per report, so re-saving never double-counts.
 */
function creditReportContributors(PDO $pdo, int $reportId): void {
    $stmt = $pdo->prepare('SELECT id, user_id, status FROM reports WHERE id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report || $report['status'] === 'draft') {
        return;
    }
    $users = $pdo->prepare('SELECT id, role FROM users WHERE id = ?');
    $award = static function (int $userId, string $eventType) use ($pdo, $users, $reportId): void {
        $points = pointValue($eventType);
        if ($points === 0) {
            return;
        }
        $users->execute([$userId]);
        $account = $users->fetch();
        if ($account) {
            awardPoint($pdo, $account, $eventType, $reportId, $points, $eventType . ':' . $reportId);
        }
    };
    foreach (reportCollaboratorIds($pdo, $reportId) as $collaboratorId) {
        $award($collaboratorId, 'report_collaborator');
    }
    $coordination = reportCoordination($pdo, $reportId);
    foreach ($coordination as $row) {
        $award((int)$row['participant_user_id'], 'in_person_coordination');
    }
    if ($coordination && !empty($report['user_id'])) {
        $award((int)$report['user_id'], 'in_person_coordination');
    }
}

/** Whether the posted in-person coordination differs from what is stored. */
function coordinationChanged(PDO $pdo, array $report, bool $isAuthor): bool {
    if (!$isAuthor || ($report['report_type'] ?? 'incident') === 'aar') {
        return false;
    }
    $stored = reportCoordination($pdo, (int)$report['id']);
    $storedIds = array_map('intval', array_column($stored, 'participant_user_id'));
    $postedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['coordination_user_ids'] ?? [])))));
    sort($storedIds);
    sort($postedIds);
    return $storedIds !== $postedIds || trim((string)($_POST['coordination_note'] ?? '')) !== (string)($stored[0]['note'] ?? '');
}
