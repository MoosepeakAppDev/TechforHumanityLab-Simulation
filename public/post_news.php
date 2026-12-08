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

function normalizeReleaseDay($value): int {
    $day = (int)$value;
    return max(1, min(5, $day));
}

function normalizeSourceDate(string $value): ?string {
    $value = trim($value);
    if ($value === '') {
        return null;
    }

    $timestamp = strtotime($value);
    return $timestamp === false ? null : date('Y-m-d', $timestamp);
}

function csvValue(array $row, array $indexes, string $name): string {
    return isset($indexes[$name]) ? trim((string)($row[$indexes[$name]] ?? '')) : '';
}

function normalizeNewsCsvHeader(string $header): string {
    return strtolower(trim(str_replace(['-', ' '], '_', $header)));
}

function normalizeNewsImagePath(?string $path): ?string {
    return safeStoredResourcePath($path);
}

function normalizeNewsMediaId($value): ?int {
    $mediaId = (int)$value;
    return $mediaId > 0 ? $mediaId : null;
}

function streamNewsCsv(PDO $pdo, string $download): void {
    $filename = $download === 'template' ? 'news-import-template.csv' : 'all-news-articles-' . date('Ymd_His') . '.csv';
    streamCsvHeaders($filename);

    $handle = fopen('php://output', 'w');
    if ($download === 'template') {
        csvRow($handle, ['headline', 'body', 'release_day', 'source_date', 'image_path', 'media_id']);
        csvRow($handle, ['Example headline', 'Article body or scenario framing text goes here.', '1', date('Y-m-d'), 'assets/uploads/media-library/example.jpg', '']);
    } else {
        csvRow($handle, ['id', 'headline', 'body', 'release_day', 'source_date', 'image_path', 'media_id', 'published_at']);
        $stmt = $pdo->query('SELECT id, headline, body, release_day, source_date, image_path, media_id, published_at FROM news_items ORDER BY release_day ASC, COALESCE(source_date, DATE(published_at)) ASC, published_at ASC');
        foreach ($stmt->fetchAll() as $item) {
            csvRow($handle, [
                $item['id'],
                $item['headline'],
                $item['body'],
                $item['release_day'],
                $item['source_date'],
                $item['image_path'],
                $item['media_id'],
                $item['published_at'],
            ]);
        }
    }

    fclose($handle);
    exit;
}

if (isset($_GET['download']) && in_array($_GET['download'], ['template', 'news'], true)) {
    streamNewsCsv($pdo, $_GET['download']);
}

$message = '';
$messageClass = 'success';
$currentDay = getCurrentSimulationDay($pdo);
$currentState = getSimulationState($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? 'single';

    if ($action === 'set_day') {
        $currentDay = normalizeReleaseDay($_POST['current_day'] ?? 1);
        $addToTimeline = !empty($_POST['add_to_timeline']);
        setSimulationSetting($pdo, 'current_day', (string)$currentDay);
        logActivity($pdo, 'simulation_day_changed', 'Simulation advanced to day ' . $currentDay, null, $user, 'public/news.php');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM news_items WHERE release_day = ?');
        $stmt->execute([$currentDay]);
        $releasedCount = (int)$stmt->fetchColumn();
        $timelineDescription = $releasedCount . ' news article' . ($releasedCount === 1 ? ' is' : 's are') . ' now available for simulation day ' . $currentDay . '.';
        if ($addToTimeline) {
            addTimelineEvent($pdo, 'Day ' . $currentDay . ' news released', $timelineDescription);
            logActivity($pdo, 'timeline_event', 'Timeline event added: Day ' . $currentDay . ' news released', $timelineDescription, $user, 'public/timeline.php');
        }
        notifyAllUsers($pdo, 'New Day ' . $currentDay . ' news released', $timelineDescription, 'public/news.php', $user['id']);
        $message = 'Simulation day updated.';
    } elseif ($action === 'set_state') {
        $requestedState = $_POST['simulation_state'] ?? 'not_started';
        if (array_key_exists($requestedState, simulationStates())) {
            $currentState = $requestedState;
            setSimulationSetting($pdo, 'simulation_state', $currentState);
            $stateLabel = simulationStateLabel($currentState);
            logActivity($pdo, 'simulation_state_changed', 'Simulation state changed to ' . $stateLabel, null, $user, 'public/post_news.php');
            notifyAllUsers($pdo, 'Simulation state changed', 'The simulation is now ' . $stateLabel . '.', 'public/news.php', $user['id']);
            $message = 'Simulation state updated.';
        } else {
            $message = 'Please select a valid simulation state.';
            $messageClass = 'error';
        }
    } elseif ($action === 'csv') {
        try {
            $handle = fopen(uploadedCsvPath($_FILES['news_csv'] ?? []), 'r');
            if ($handle === false) {
                throw new RuntimeException('The CSV file could not be read.');
            }

            $header = fgetcsv($handle, null, ',', '"', '\\');
            if ($header === false) {
                throw new RuntimeException('The CSV file is empty.');
            }

            $indexes = [];
            foreach ($header as $index => $column) {
                $indexes[normalizeNewsCsvHeader((string)$column)] = $index;
            }

            foreach (['headline', 'body'] as $requiredColumn) {
                if (!isset($indexes[$requiredColumn])) {
                    throw new RuntimeException('CSV must include headline and body columns.');
                }
            }

            $inserted = 0;
            $stmt = $pdo->prepare('INSERT INTO news_items (headline, body, release_day, source_date, image_path, media_id) VALUES (?, ?, ?, ?, ?, ?)');
            while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                $headline = csvValue($row, $indexes, 'headline');
                $body = csvValue($row, $indexes, 'body');
                if ($headline === '' || $body === '') {
                    continue;
                }

                $dayValue = csvValue($row, $indexes, 'release_day');
                if ($dayValue === '') {
                    $dayValue = csvValue($row, $indexes, 'day');
                }
                $releaseDay = normalizeReleaseDay($dayValue === '' ? 1 : $dayValue);

                $sourceDate = csvValue($row, $indexes, 'source_date');
                if ($sourceDate === '') {
                    $sourceDate = csvValue($row, $indexes, 'date');
                }

                $imagePath = csvValue($row, $indexes, 'image_path');
                if ($imagePath === '') {
                    $imagePath = csvValue($row, $indexes, 'image_url');
                }
                if ($imagePath === '') {
                    $imagePath = csvValue($row, $indexes, 'media_path');
                }

                $stmt->execute([
                    $headline,
                    $body,
                    $releaseDay,
                    normalizeSourceDate($sourceDate),
                    normalizeNewsImagePath($imagePath),
                    normalizeNewsMediaId(csvValue($row, $indexes, 'media_id')),
                ]);
                $inserted++;
            }
            fclose($handle);

            if ($inserted > 0) {
                logActivity($pdo, 'news_imported', $inserted . ' scheduled news article' . ($inserted === 1 ? '' : 's') . ' imported', null, $user, 'public/post_news.php');
            }
            $message = $inserted . ' news article' . ($inserted === 1 ? '' : 's') . ' imported.';
        } catch (Throwable $e) {
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
            }
            $message = $e->getMessage();
            $messageClass = 'error';
        }
    } else {
        if ($action === 'update') {
            $newsId = (int)($_POST['id'] ?? 0);
            $headline = trim($_POST['headline'] ?? '');
            $body = trim($_POST['body'] ?? '');
            $releaseDay = normalizeReleaseDay($_POST['release_day'] ?? 1);
            $sourceDate = normalizeSourceDate((string)($_POST['source_date'] ?? ''));
            $imagePath = normalizeNewsImagePath($_POST['image_path'] ?? null);
            $mediaId = normalizeNewsMediaId($_POST['media_id'] ?? null);

            if ($newsId > 0 && $headline !== '' && $body !== '') {
                $stmt = $pdo->prepare('UPDATE news_items SET headline = ?, body = ?, release_day = ?, source_date = ?, image_path = ?, media_id = ? WHERE id = ?');
                $stmt->execute([$headline, $body, $releaseDay, $sourceDate, $imagePath, $mediaId, $newsId]);
                logActivity($pdo, 'news_updated', 'News article updated: ' . $headline, $body, $user, 'public/news_article.php?id=' . $newsId);
                $message = 'News article updated.';
            } else {
                $message = 'Please provide a valid article, headline, and body.';
                $messageClass = 'error';
            }
        } else {
            $headline = trim($_POST['headline'] ?? '');
            $body = trim($_POST['body'] ?? '');
            $releaseDay = normalizeReleaseDay($_POST['release_day'] ?? 1);
            $sourceDate = normalizeSourceDate((string)($_POST['source_date'] ?? ''));
            $imagePath = normalizeNewsImagePath($_POST['image_path'] ?? null);
            $mediaId = normalizeNewsMediaId($_POST['media_id'] ?? null);

            if ($headline !== '' && $body !== '') {
                $stmt = $pdo->prepare('INSERT INTO news_items (headline, body, release_day, source_date, image_path, media_id) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->execute([$headline, $body, $releaseDay, $sourceDate, $imagePath, $mediaId]);
                logActivity($pdo, 'news_scheduled', 'News scheduled for day ' . $releaseDay . ': ' . $headline, $body, $user, 'public/news.php');
                $message = 'News article scheduled.';
            } else {
                $message = 'Please provide both a headline and body.';
                $messageClass = 'error';
            }
        }
    }
}

$currentDay = getCurrentSimulationDay($pdo);
$currentState = getSimulationState($pdo);
$editArticleId = (int)($_GET['edit'] ?? 0);
$editArticle = null;
if ($editArticleId > 0) {
    $editStmt = $pdo->prepare('SELECT * FROM news_items WHERE id = ? LIMIT 1');
    $editStmt->execute([$editArticleId]);
    $editArticle = $editStmt->fetch() ?: null;
}
$scheduledTotal = (int)$pdo->query('SELECT COUNT(*) FROM news_items')->fetchColumn();
$scheduledLimit = 40;
$stmt = $pdo->query('SELECT id, headline, body, release_day, source_date, image_path, media_id, published_at FROM news_items ORDER BY release_day ASC, COALESCE(source_date, DATE(published_at)) ASC, published_at DESC LIMIT ' . $scheduledLimit);
$scheduledNews = $stmt->fetchAll();
$mediaItems = $pdo->query('SELECT id, title, file_path FROM media_library ORDER BY title ASC')->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>News Release Schedule</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>News Release Schedule</h1>
      <p><?= htmlspecialchars(simulationStateLabel($currentState)) ?> · Day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>

    <section class="grid">
      <article class="card">
        <h2>Scenario Day Controls</h2>
        <p class="form-note">Advance days, pause, resume, complete the exercise, and preview released content from the Control Center.</p>
        <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/simulation_control.php')) ?>">Open Control Center</a></p>
      </article>
      <form method="post" class="card" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="csv">
        <h2>Import CSV</h2>
        <p class="form-note">Columns: headline, body, release_day or day, source_date or date, optional image_path/image_url/media_path, optional media_id.</p>
        <p>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/post_news.php?download=template')) ?>">Download CSV Template</a>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/post_news.php?download=news')) ?>">Download All News CSV</a>
        </p>
        <label>CSV file</label>
        <input type="file" name="news_csv" accept=".csv,text/csv" required>
        <button type="submit">Import Articles</button>
      </form>
    </section>

    <?php if ($editArticle): ?>
      <form method="post" class="card">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="id" value="<?= (int)$editArticle['id'] ?>">
        <div class="panel-heading">
          <h2>Edit Article</h2>
          <a href="<?= htmlspecialchars(appUrl('public/news_article.php?id=' . (int)$editArticle['id'])) ?>">Open Article</a>
        </div>
        <label>Headline</label>
        <input type="text" name="headline" value="<?= htmlspecialchars($editArticle['headline']) ?>" required>
        <label>Body</label>
        <textarea name="body" rows="8" required><?= htmlspecialchars($editArticle['body']) ?></textarea>
        <label>Release day</label>
        <select name="release_day">
          <?php for ($day = 1; $day <= 5; $day++): ?>
            <option value="<?= $day ?>" <?= (int)$editArticle['release_day'] === $day ? 'selected' : '' ?>>Day <?= $day ?></option>
          <?php endfor; ?>
        </select>
        <label>Article date</label>
        <input type="date" name="source_date" value="<?= htmlspecialchars($editArticle['source_date'] ?? '') ?>">
        <label>Media library image</label>
        <select name="media_id">
          <option value="">No library image</option>
          <?php foreach ($mediaItems as $media): ?>
            <option value="<?= (int)$media['id'] ?>" <?= (int)($editArticle['media_id'] ?? 0) === (int)$media['id'] ? 'selected' : '' ?>><?= htmlspecialchars($media['title']) ?></option>
          <?php endforeach; ?>
        </select>
        <label>Image path or HTTPS image URL</label>
        <input type="text" name="image_path" value="<?= htmlspecialchars($editArticle['image_path'] ?? '') ?>" placeholder="assets/uploads/media-library/example.jpg">
        <button type="submit">Save Article</button>
      </form>
    <?php elseif ($editArticleId > 0): ?>
      <p class="error">That news article could not be found.</p>
    <?php endif; ?>

    <form method="post" class="card">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="single">
      <h2>Schedule One Article</h2>
      <label>Headline</label>
      <input type="text" name="headline" required>
      <label>Body</label>
      <textarea name="body" rows="8" required></textarea>
      <label>Release day</label>
      <select name="release_day">
        <?php for ($day = 1; $day <= 5; $day++): ?>
          <option value="<?= $day ?>">Day <?= $day ?></option>
        <?php endfor; ?>
      </select>
      <label>Article date</label>
      <input type="date" name="source_date">
      <label>Media library image</label>
      <select name="media_id">
        <option value="">No library image</option>
        <?php foreach ($mediaItems as $media): ?>
          <option value="<?= (int)$media['id'] ?>"><?= htmlspecialchars($media['title']) ?></option>
        <?php endforeach; ?>
      </select>
      <label>Image path or HTTPS image URL</label>
      <input type="text" name="image_path" placeholder="assets/uploads/media-library/example.jpg">
      <button type="submit">Schedule Article</button>
    </form>

    <section class="card">
      <div class="panel-heading">
        <h2>Scheduled Articles</h2>
        <span class="form-note">Showing <?= count($scheduledNews) ?> of <?= (int)$scheduledTotal ?> scheduled articles</span>
      </div>
      <div class="schedule-list">
        <?php if (!$scheduledNews): ?><p class="empty-state">No news articles have been scheduled.</p><?php endif; ?>
        <?php foreach ($scheduledNews as $item): ?>
          <article class="schedule-row <?= (int)$item['release_day'] <= $currentDay ? 'released' : '' ?>">
            <div>
              <strong><?= htmlspecialchars($item['headline']) ?></strong>
              <small>Day <?= (int)$item['release_day'] ?><?= $item['source_date'] ? ' · ' . htmlspecialchars($item['source_date']) : '' ?></small>
            </div>
            <div class="schedule-actions">
              <span><?= (int)$item['release_day'] <= $currentDay ? 'Released' : 'Queued' ?></span>
              <a href="<?= htmlspecialchars(appUrl('public/post_news.php?edit=' . (int)$item['id'])) ?>">Edit</a>
              <?php if ((int)$item['release_day'] <= $currentDay): ?><a href="<?= htmlspecialchars(appUrl('public/news_article.php?id=' . (int)$item['id'])) ?>">Open</a><?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
</body>
</html>
