<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();
$currentDay = getCurrentSimulationDay($pdo);
$articleId = (int)($_GET['id'] ?? $_POST['news_item_id'] ?? 0);
$message = '';
$messageClass = 'success';
$lockMessage = simulationWriteLockMessage($pdo, $user, 'news_comment');

function newsImageCandidates(PDO $pdo, array $article): array {
    $images = [];
    $addImage = static function (?string $path, string $alt) use (&$images): void {
        $url = appResourceUrl($path);
        if ($url === '') {
            return;
        }
        $key = strtolower($url);
        if (isset($images[$key])) {
            return;
        }
        $images[$key] = ['url' => $url, 'alt' => $alt];
    };

    $addImage($article['image_path'] ?? null, (string)($article['headline'] ?? 'News article image'));

    $mediaId = (int)($article['media_id'] ?? 0);
    if ($mediaId > 0) {
        $stmt = $pdo->prepare('SELECT file_path, alt_text, title FROM media_library WHERE id = ? LIMIT 1');
        $stmt->execute([$mediaId]);
        $media = $stmt->fetch();
        if ($media) {
            $addImage($media['file_path'] ?? null, (string)($media['alt_text'] ?: $media['title'] ?: ($article['headline'] ?? 'News article image')));
        }
    }

    foreach (extractNewsBodyImageReferences((string)($article['body'] ?? '')) as $path) {
        $addImage($path, (string)($article['headline'] ?? 'News article image'));
    }

    return array_values($images);
}

function extractNewsBodyImageReferences(string $body): array {
    $paths = [];
    if (preg_match_all('/!\[[^\]]*\]\(([^)]+)\)/', $body, $matches)) {
        foreach ($matches[1] as $match) {
            $paths[] = trim($match, " \t\n\r\0\x0B\"'");
        }
    }

    foreach (preg_split('/\R/', $body) as $line) {
        $line = trim($line);
        if (preg_match('#^(https?://\S+\.(?:jpe?g|png|gif|webp)(?:\?\S*)?|assets/uploads/(?:media-library|map-injects)/[A-Za-z0-9._~/%+-]+\.(?:jpe?g|png|gif|webp))$#i', $line)) {
            $paths[] = $line;
        }
    }

    return $paths;
}

function articleBodyWithoutStandaloneImageReferences(string $body): string {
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

$stmt = $pdo->prepare("SELECT * FROM news_items WHERE id = ? AND (release_day <= ? OR ? IN ('admin', 'red_team')) LIMIT 1");
$stmt->execute([$articleId, $currentDay, $user['role'] ?? 'student']);
$article = $stmt->fetch();
if ($article && ($user['role'] ?? '') === 'student') {
    $readStmt = $pdo->prepare('INSERT INTO news_reads (user_id, news_item_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE read_at = CURRENT_TIMESTAMP');
    $readStmt->execute([(int)$user['id'], (int)$article['id']]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $commentText = trim((string)($_POST['comment_text'] ?? ''));

    if (!$article) {
        $message = 'That article is not available.';
        $messageClass = 'error';
    } elseif ($lockMessage !== null) {
        $message = $lockMessage;
        $messageClass = 'error';
    } elseif ($commentText === '') {
        $message = 'Please enter a comment.';
        $messageClass = 'error';
    } else {
        $insert = $pdo->prepare('INSERT INTO news_comments (news_item_id, user_id, author_name, author_role, comment_text) VALUES (?, ?, ?, ?, ?)');
        $insert->execute([(int)$article['id'], (int)$user['id'], $user['full_name'], $user['role'], $commentText]);
        awardPoint($pdo, $user, 'news_comment', (int)$pdo->lastInsertId());
        logActivity($pdo, 'news_comment_added', 'Comment added to news: ' . $article['headline'], $commentText, $user, 'public/news_article.php?id=' . (int)$article['id']);
        $message = 'Comment posted.';
    }

    $stmt->execute([$articleId, $currentDay, $user['role'] ?? 'student']);
    $article = $stmt->fetch();
}

$comments = [];
$articleImages = [];
if ($article) {
    $articleImages = newsImageCandidates($pdo, $article);
    $commentStmt = $pdo->prepare('SELECT * FROM news_comments WHERE news_item_id = ? ORDER BY created_at ASC');
    $commentStmt->execute([(int)$article['id']]);
    $comments = $commentStmt->fetchAll();
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($article['headline'] ?? 'News Article') ?></title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Simulation News</h1>
      <p>Article discussion</p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <?php if (!$article): ?>
      <article class="card">
        <h2>Article Not Available</h2>
        <p>This news article could not be found or has not been released yet.</p>
        <p><a href="<?= htmlspecialchars(appUrl('public/news.php')) ?>">Return to news</a></p>
      </article>
    <?php else: ?>
      <article class="card news-article-detail">
        <div class="panel-heading">
          <h2><?= htmlspecialchars($article['headline']) ?></h2>
          <?php if (($user['role'] ?? '') === 'admin'): ?><a href="<?= htmlspecialchars(appUrl('public/post_news.php?edit=' . (int)$article['id'])) ?>">Edit Article</a><?php endif; ?>
        </div>
        <?php if ($articleImages): ?>
          <div class="news-article-media">
            <?php foreach ($articleImages as $image): ?>
              <figure>
                <img src="<?= htmlspecialchars($image['url']) ?>" alt="<?= htmlspecialchars($image['alt']) ?>">
              </figure>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <p><?= nl2br(htmlspecialchars(articleBodyWithoutStandaloneImageReferences((string)$article['body']))) ?></p>
        <p class="news-card-meta">
          <span>Day <?= (int)$article['release_day'] ?><?= $article['source_date'] ? ' · ' . htmlspecialchars($article['source_date']) : '' ?></span>
          <a href="<?= htmlspecialchars(appUrl('public/news.php')) ?>">All news</a>
        </p>
      </article>

      <section class="card">
        <h2>Comments</h2>
        <?php if ($lockMessage): ?><p class="error"><?= htmlspecialchars($lockMessage) ?></p><?php endif; ?>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="news_item_id" value="<?= (int)$article['id'] ?>">
          <label>Add a comment</label>
          <textarea name="comment_text" rows="4" required <?= $lockMessage ? 'disabled' : '' ?>></textarea>
          <button type="submit" <?= $lockMessage ? 'disabled' : '' ?>>Post Comment</button>
        </form>
        <div class="comment-list">
          <?php if (!$comments): ?><p class="empty-state">No comments yet.</p><?php endif; ?>
          <?php foreach ($comments as $comment): ?>
            <?php $commentRole = (string)($comment['author_role'] ?? ''); ?>
            <article class="feed-item">
              <strong><?= htmlspecialchars($comment['author_name']) ?></strong>
              <small><?= htmlspecialchars($auth->getRoles()[$commentRole] ?? ($commentRole ?: 'Participant')) ?> · <?= htmlspecialchars($comment['created_at']) ?></small>
              <p><?= nl2br(htmlspecialchars($comment['comment_text'])) ?></p>
            </article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>
