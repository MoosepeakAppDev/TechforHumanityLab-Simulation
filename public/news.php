<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$currentDay = getCurrentSimulationDay($pdo);
$currentState = getSimulationState($pdo);

function firstNewsBodyImageReference(string $body): string {
    if (preg_match('/!\[[^\]]*\]\(([^)]+)\)/', $body, $match)) {
        return trim($match[1], " \t\n\r\0\x0B\"'");
    }
    foreach (preg_split('/\R/', $body) as $line) {
        $line = trim($line);
        if (preg_match('#^(https?://\S+\.(?:jpe?g|png|gif|webp)(?:\?\S*)?|assets/uploads/(?:media-library|map-injects)/[A-Za-z0-9._~/%+-]+\.(?:jpe?g|png|gif|webp))$#i', $line)) {
            return $line;
        }
    }

    return '';
}

function newsPreviewText(string $body): string {
    $body = preg_replace('/!\[[^\]]*\]\(([^)]+)\)/', '', $body);
    $lines = [];
    foreach (preg_split('/\R/', (string)$body) as $line) {
        if (preg_match('#^\s*(?:https?://\S+\.(?:jpe?g|png|gif|webp)(?:\?\S*)?|assets/uploads/(?:media-library|map-injects)/[A-Za-z0-9._~/%+-]+\.(?:jpe?g|png|gif|webp))\s*$#i', $line)) {
            continue;
        }
        $lines[] = $line;
    }

    return trim(implode("\n", $lines));
}

$stmt = $pdo->prepare('SELECT ni.*, ml.file_path AS media_file_path, ml.alt_text AS media_alt_text, ml.title AS media_title FROM news_items ni LEFT JOIN media_library ml ON ml.id = ni.media_id WHERE ni.release_day <= ? ORDER BY ni.release_day DESC, COALESCE(ni.source_date, DATE(ni.published_at)) DESC, ni.published_at DESC LIMIT 20');
$stmt->execute([$currentDay]);
$news = $stmt->fetchAll();
if (($user['role'] ?? '') === 'student' && $news) {
    recordStudentTaskEvent($pdo, $user, 'news_viewed', $currentDay);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Simulation News</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Simulation News</h1>
      <p><?= htmlspecialchars(simulationStateLabel($currentState)) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <h2>Live Scenario Articles</h2>
    <p class="form-note">Showing articles released through simulation day <?= (int)$currentDay ?>.</p>
    <?php if ($user['role'] === 'admin'): ?><p><a href="<?= htmlspecialchars(appUrl('public/simulation_control.php')) ?>">Open Control Center</a> · <a href="<?= htmlspecialchars(appUrl('public/post_news.php')) ?>">Manage news schedule</a></p><?php endif; ?>
    <?php foreach ($news as $item): ?>
      <?php
        $bodyImagePath = firstNewsBodyImageReference((string)$item['body']);
        $thumbUrl = appResourceUrl($item['image_path'] ?: ($item['media_file_path'] ?? '') ?: $bodyImagePath);
        $summary = newsPreviewText((string)$item['body']);
      ?>
      <article class="card news-list-card <?= $thumbUrl === '' ? 'news-list-card-text' : '' ?>">
        <?php if ($thumbUrl !== ''): ?>
          <img src="<?= htmlspecialchars($thumbUrl) ?>" alt="<?= htmlspecialchars($item['media_alt_text'] ?: $item['media_title'] ?: $item['headline']) ?>">
        <?php endif; ?>
        <div>
          <h3><a href="<?= htmlspecialchars(appUrl('public/news_article.php?id=' . (int)$item['id'])) ?>"><?= htmlspecialchars($item['headline']) ?></a></h3>
          <p><?= htmlspecialchars($summary) ?></p>
          <small>Day <?= (int)$item['release_day'] ?><?= $item['source_date'] ? ' · ' . htmlspecialchars($item['source_date']) : '' ?></small>
        </div>
      </article>
    <?php endforeach; ?>
    <?php if (!$news): ?><p class="empty-state">No news articles have been released for this simulation day.</p><?php endif; ?>
  </main>
</body>
</html>
