<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin', 'red_team']);
$message = '';
$messageClass = 'success';

function storeMediaUpload(array $file): string {
    $path = safeUploadedImagePath($file, 'assets/uploads/media-library', 8 * 1024 * 1024);
    if ($path === null) {
        throw new RuntimeException('Please upload a media file.');
    }
    return $path;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? 'upload';
    try {
        if ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare('SELECT file_path FROM media_library WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $path = $stmt->fetchColumn();
            $delete = $pdo->prepare('DELETE FROM media_library WHERE id = ?');
            $delete->execute([$id]);
            logActivity($pdo, 'media_uploaded', 'Media library item removed', (string)$path, $user, 'public/media_library.php');
            $message = 'Media item removed from library.';
        } else {
            $title = trim($_POST['title'] ?? '');
            $altText = trim($_POST['alt_text'] ?? '');
            if ($title === '') {
                throw new RuntimeException('Please provide a media title.');
            }
            $path = storeMediaUpload($_FILES['media_file'] ?? []);
            $stmt = $pdo->prepare('INSERT INTO media_library (title, file_path, alt_text, uploaded_by_user_id, uploaded_by_name) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$title, $path, $altText ?: null, (int)$user['id'], $user['full_name']]);
            logActivity($pdo, 'media_uploaded', 'Media uploaded: ' . $title, $path, $user, 'public/media_library.php');
            $message = 'Media uploaded.';
        }
    } catch (Throwable $e) {
        $message = $e->getMessage();
        $messageClass = 'error';
    }
}

$items = $pdo->query('SELECT * FROM media_library ORDER BY created_at DESC')->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Media Library</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>
  <header class="topbar">
    <div><h1>Media Library</h1><p>Reusable images for news and map incidents</p></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main id="main-content" class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="dashboard-grid">
      <article class="dashboard-panel">
        <h2>Upload Media</h2>
        <form method="post" enctype="multipart/form-data">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="upload">
          <label>Title</label>
          <input type="text" name="title" required>
          <label>Alt text</label>
          <input type="text" name="alt_text">
          <label>Image file</label>
          <input type="file" name="media_file" accept="image/jpeg,image/png,image/gif,image/webp" required>
          <button type="submit">Upload</button>
        </form>
      </article>
      <article class="dashboard-panel panel-wide">
        <h2>Library</h2>
        <div class="media-grid">
          <?php if (!$items): ?><p class="empty-state">No media items yet.</p><?php endif; ?>
          <?php foreach ($items as $item): ?>
            <article class="feed-item">
              <img class="media-thumb" src="<?= htmlspecialchars(appResourceUrl($item['file_path'])) ?>" alt="<?= htmlspecialchars($item['alt_text'] ?: $item['title']) ?>">
              <strong><?= htmlspecialchars($item['title']) ?></strong>
              <small><?= htmlspecialchars($item['file_path']) ?></small>
              <form method="post" class="inline-form compact-inline-form" onsubmit="return confirm('Remove this media item from the library? Existing content that references its file path may still use the image file.');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                <button type="submit">Remove</button>
              </form>
            </article>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  </main>
</body>
</html>
