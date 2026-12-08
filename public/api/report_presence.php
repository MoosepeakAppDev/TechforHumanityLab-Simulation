<?php
// POST report_id=N            -> heartbeat; returns others editing this report now
// POST report_id=N&leave=1    -> the edit page was closed
require __DIR__ . '/../../includes/api.php';

[$pdo, $user] = apiBootstrap();
apiVerifyCsrf();
apiReleaseSession();
$reportId = (int)($_POST['report_id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM reports WHERE id = ? LIMIT 1');
$stmt->execute([$reportId]);
$report = $stmt->fetch();
if (!$report || !canEditReport($pdo, $user, $report)) {
    apiJson(['error' => 'forbidden'], 403);
}
if (!empty($_POST['leave'])) {
    $pdo->prepare('DELETE FROM report_edit_sessions WHERE report_id = ? AND user_id = ?')->execute([$reportId, (int)$user['id']]);
    apiJson(['ok' => true]);
}
$editors = touchReportEditSession($pdo, $reportId, $user);
apiJson([
    'editors' => array_map(static fn($row) => $row['user_name'], $editors),
    'content_hash' => reportContentHash($report),
    'last_edited_by' => $report['last_edited_by_name'],
]);
