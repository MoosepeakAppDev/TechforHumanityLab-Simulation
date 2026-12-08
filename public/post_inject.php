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

function normalizeInjectReleaseDay($value): int {
    $day = (int)$value;
    return max(1, min(5, $day));
}

function csvValue(array $row, array $indexes, string $name): string {
    return isset($indexes[$name]) ? trim((string)($row[$indexes[$name]] ?? '')) : '';
}

function streamInjectCsv(PDO $pdo, string $download): void {
    $filename = $download === 'template' ? 'map-inject-template.csv' : 'all-map-injects-' . date('Ymd_His') . '.csv';
    streamCsvHeaders($filename);

    $handle = fopen('php://output', 'w');
    if ($download === 'template') {
        csvRow($handle, ['title', 'description', 'address', 'latitude', 'longitude', 'release_day', 'image_path', 'required_roles', 'article_id', 'document_url']);
        csvRow($handle, ['Example map inject', 'Incident description or control-cell inject text.', '1 Times Square, New York, NY', '', '', '1', '', 'Mayor; EMS', '', '']);
    } else {
        csvRow($handle, ['id', 'title', 'description', 'address', 'latitude', 'longitude', 'release_day', 'image_path', 'created_at']);
        $stmt = $pdo->query('SELECT id, title, description, location, latitude, longitude, release_day, image_path, created_at FROM map_injects ORDER BY release_day ASC, created_at ASC');
        foreach ($stmt->fetchAll() as $inject) {
            csvRow($handle, [
                $inject['id'],
                $inject['title'],
                $inject['description'],
                $inject['location'],
                $inject['latitude'],
                $inject['longitude'],
                $inject['release_day'],
                $inject['image_path'],
                $inject['created_at'],
            ]);
        }
    }

    fclose($handle);
    exit;
}

function validInjectCoordinates(string $latitude, string $longitude): bool {
    if (trim($latitude) === '' && trim($longitude) === '') {
        return true;
    }

    // Both or neither: half a coordinate leaves an incident off the map.
    return normalizeCoordinatePair($latitude, $longitude)[0] !== null;
}

    function geocodeInjectLocation(string $location): ?array {
      static $cache = [];
      $cacheKey = strtolower(trim($location));
      if ($cacheKey === '') {
        return null;
      }
      if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
      }

      $query = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=' . rawurlencode($location);
      $context = stream_context_create([
        'http' => [
          'method' => 'GET',
          'timeout' => 8,
          'ignore_errors' => true,
          'header' => "User-Agent: Simulation Platform map importer\r\nAccept: application/json\r\n",
        ],
      ]);
      $response = @file_get_contents($query, false, $context);
      $results = $response === false ? null : json_decode($response, true);
      if (!is_array($results) || empty($results[0])) {
        $cache[$cacheKey] = null;
        return null;
      }

      $latitude = filter_var($results[0]['lat'] ?? null, FILTER_VALIDATE_FLOAT);
      $longitude = filter_var($results[0]['lon'] ?? null, FILTER_VALIDATE_FLOAT);
      if ($latitude === false || $longitude === false || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        $cache[$cacheKey] = null;
        return null;
      }

      $cache[$cacheKey] = ['latitude' => (float)$latitude, 'longitude' => (float)$longitude];
      return $cache[$cacheKey];
    }

    function resolveInjectCoordinates(string $location, ?float $latitude, ?float $longitude): array {
      if ($latitude !== null && $longitude !== null) {
        return [$latitude, $longitude];
      }

      $coordinates = geocodeInjectLocation($location);
      return $coordinates
        ? [$coordinates['latitude'], $coordinates['longitude']]
        : [null, null];
    }

function storeInjectUpload(array $file): ?string {
    return safeUploadedImagePath($file, 'assets/uploads/map-injects', 5 * 1024 * 1024);
}

function notifyMapInjectPublished(PDO $pdo, string $title, array $user): void {
    logActivity($pdo, 'map_inject_added', 'Map inject added: ' . $title, null, $user, 'public/map_live.php');
    notifyAllUsers($pdo, 'New map inject posted', $title . ' has been added to the live map.', 'public/map_live.php', (int)$user['id']);
}

function injectSupportFieldsHtml(array $positions, array $newsItems, ?array $inject, string $idSuffix): string {
    $required = $inject ? injectRequiredPositions($inject) : [];
    $html = '<label for="required-positions-' . $idSuffix . '">Required / responsible roles (students in these roles see it under My Incidents)</label>';
    $html .= '<select id="required-positions-' . $idSuffix . '" name="required_positions[]" multiple size="5">';
    foreach ($positions as $position) {
        $html .= '<option value="' . htmlspecialchars($position, ENT_QUOTES, 'UTF-8') . '"' . (in_array($position, $required, true) ? ' selected' : '') . '>' . htmlspecialchars($position, ENT_QUOTES, 'UTF-8') . '</option>';
    }
    $html .= '</select>';
    $html .= '<label for="news-item-' . $idSuffix . '">Supporting article</label><select id="news-item-' . $idSuffix . '" name="news_item_id"><option value="">None</option>';
    foreach ($newsItems as $item) {
        $html .= '<option value="' . (int)$item['id'] . '"' . ((int)($inject['news_item_id'] ?? 0) === (int)$item['id'] ? ' selected' : '') . '>Day ' . (int)$item['release_day'] . ' · ' . htmlspecialchars((string)$item['headline'], ENT_QUOTES, 'UTF-8') . '</option>';
    }
    $html .= '</select>';
    $html .= '<label for="document-url-' . $idSuffix . '">Supporting document link (https:// or media library file)</label><input id="document-url-' . $idSuffix . '" type="text" name="document_url" value="' . htmlspecialchars((string)($inject['document_url'] ?? ''), ENT_QUOTES, 'UTF-8') . '" placeholder="Optional">';
    return $html;
}

if (isset($_GET['download']) && in_array($_GET['download'], ['template', 'injects'], true)) {
    streamInjectCsv($pdo, $_GET['download']);
}

function removeInjectImage(?string $imagePath): void {
    if (!$imagePath) {
        return;
    }

    $uploadDir = realpath(dirname(__DIR__) . '/assets/uploads/map-injects');
    $filePath = realpath(dirname(__DIR__) . '/' . ltrim($imagePath, '/'));
    if ($uploadDir === false || $filePath === false) {
        return;
    }

    if (strpos($filePath, $uploadDir . DIRECTORY_SEPARATOR) === 0 && is_file($filePath)) {
        unlink($filePath);
    }
}

$message = '';
$messageClass = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? 'create';

  if ($action === 'clear') {
    $injectId = (int)($_POST['inject_id'] ?? 0);
    $stmt = $pdo->prepare('UPDATE map_injects SET is_cleared = 1, cleared_at = NOW(), cleared_by_user_id = ?, cleared_by_name = ? WHERE id = ? AND is_cleared = 0');
    $stmt->execute([(int)$user['id'], $user['full_name'], $injectId]);
    if ($stmt->rowCount() > 0) {
      logActivity($pdo, 'map_inject_cleared', 'Map inject cleared', 'Incident #' . $injectId . ' was cleared by ' . $user['full_name'] . '.', $user, 'public/map_live.php');
      $message = 'Incident cleared from the live map and incident board.';
    } else {
      $message = 'Incident was already cleared or could not be found.';
      $messageClass = 'error';
    }
  } elseif ($action === 'geocode_missing') {
    try {
      $missingStmt = $pdo->query('SELECT id, location, latitude, longitude FROM map_injects ORDER BY id ASC');
      $updateStmt = $pdo->prepare('UPDATE map_injects SET latitude = ?, longitude = ? WHERE id = ?');
      $resolved = 0;
      $unresolved = 0;
      foreach (array_filter($missingStmt->fetchAll(), static fn($row) => !injectHasMapLocation($row)) as $missingInject) {
        $coordinates = geocodeInjectLocation((string)$missingInject['location']);
        if ($coordinates) {
          $updateStmt->execute([$coordinates['latitude'], $coordinates['longitude'], (int)$missingInject['id']]);
          $resolved++;
        } else {
          $unresolved++;
        }
        usleep(1100000);
      }
      $message = $resolved . ' incident' . ($resolved === 1 ? '' : 's') . ' geocoded and stored.' . ($unresolved > 0 ? ' ' . $unresolved . ' could not be located.' : '');
      logActivity($pdo, 'map_injects_geocoded', 'Missing map inject coordinates resolved', $message, $user, 'public/post_inject.php');
    } catch (Throwable $e) {
      $message = $e->getMessage();
      $messageClass = 'error';
    }
  } elseif ($action === 'delete') {
        $injectId = (int)($_POST['inject_id'] ?? 0);
        if ($injectId > 0) {
            $stmt = $pdo->prepare('SELECT image_path FROM map_injects WHERE id = ? LIMIT 1');
            $stmt->execute([$injectId]);
            $inject = $stmt->fetch();
            if ($inject) {
                removeInjectImage($inject['image_path'] ?? null);
                $deleteStmt = $pdo->prepare('DELETE FROM map_injects WHERE id = ?');
                $deleteStmt->execute([$injectId]);
                logActivity($pdo, 'map_inject_removed', 'Map inject removed', null, $user, 'public/map_live.php');
                $message = 'Map inject removed.';
            } else {
                $message = 'Map inject not found.';
                $messageClass = 'error';
            }
        } else {
            $message = 'Invalid map inject selection.';
            $messageClass = 'error';
        }
    } elseif ($action === 'update_day') {
        $injectId = (int)($_POST['inject_id'] ?? 0);
        $releaseDay = normalizeInjectReleaseDay($_POST['release_day'] ?? 1);
        if ($injectId > 0) {
            $stmt = $pdo->prepare('SELECT title FROM map_injects WHERE id = ? LIMIT 1');
            $stmt->execute([$injectId]);
            $injectTitle = (string)$stmt->fetchColumn();
            if ($injectTitle !== '') {
                $updateStmt = $pdo->prepare('UPDATE map_injects SET release_day = ? WHERE id = ?');
                $updateStmt->execute([$releaseDay, $injectId]);
                logActivity($pdo, 'map_inject_scheduled', 'Map inject assigned to day ' . $releaseDay . ': ' . $injectTitle, null, $user, 'public/post_inject.php');
                $message = 'Map inject release day updated.';
            } else {
                $message = 'Map inject not found.';
                $messageClass = 'error';
            }
        } else {
            $message = 'Invalid map inject selection.';
            $messageClass = 'error';
        }
    } elseif ($action === 'update') {
        $injectId = (int)($_POST['inject_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $latitude = trim($_POST['latitude'] ?? '');
        $longitude = trim($_POST['longitude'] ?? '');
        $releaseDay = normalizeInjectReleaseDay($_POST['release_day'] ?? 1);
        $imagePathInput = trim($_POST['image_path'] ?? '');
        $mediaId = (int)($_POST['media_id'] ?? 0);
        $clearImage = !empty($_POST['clear_image']);
        $validCoordinates = validInjectCoordinates($latitude, $longitude);
        $latValue = $validCoordinates ? normalizeCoordinatePair($latitude, $longitude)[0] : null;
        $lngValue = $validCoordinates ? normalizeCoordinatePair($latitude, $longitude)[1] : null;

        if ($injectId <= 0 || $title === '' || $description === '' || $location === '' || !$validCoordinates) {
            $message = 'Please complete title, description, address/location, and provide either valid coordinates or leave both coordinate fields blank.';
            $messageClass = 'error';
        } else {
            try {
                $stmt = $pdo->prepare('SELECT title, image_path FROM map_injects WHERE id = ? LIMIT 1');
                $stmt->execute([$injectId]);
                $existingInject = $stmt->fetch();
                if (!$existingInject) {
                    throw new RuntimeException('Map inject not found.');
                }

                $newUploadPath = storeInjectUpload($_FILES['image'] ?? []);
                $nextImagePath = $existingInject['image_path'] ?? null;
                if ($clearImage) {
                    removeInjectImage($nextImagePath);
                    $nextImagePath = null;
                }
                if (!$clearImage && $imagePathInput !== '') {
                    $imagePathInput = safeStoredResourcePath($imagePathInput);
                    if ($imagePathInput === null) {
                        throw new RuntimeException('Image paths must be HTTPS URLs or files uploaded through the map inject/media library tools.');
                    }
                    if ($imagePathInput !== $nextImagePath) {
                        removeInjectImage($nextImagePath);
                    }
                    $nextImagePath = $imagePathInput;
                }
                if (!$clearImage && $mediaId > 0) {
                    $mediaStmt = $pdo->prepare('SELECT file_path FROM media_library WHERE id = ? LIMIT 1');
                    $mediaStmt->execute([$mediaId]);
                    $mediaPath = $mediaStmt->fetchColumn();
                    if ($mediaPath) {
                        if ($mediaPath !== $nextImagePath) {
                            removeInjectImage($nextImagePath);
                        }
                        $nextImagePath = $mediaPath;
                    }
                }
                if ($newUploadPath !== null) {
                    removeInjectImage($nextImagePath);
                    $nextImagePath = $newUploadPath;
                }

                  [$latValue, $lngValue] = resolveInjectCoordinates($location, $latValue, $lngValue);

                $updateStmt = $pdo->prepare('UPDATE map_injects SET title = ?, description = ?, location = ?, latitude = ?, longitude = ?, image_path = ?, media_id = ?, release_day = ? WHERE id = ?');
                $updateStmt->execute([$title, $description, $location, $latValue, $lngValue, $nextImagePath, $mediaId > 0 ? $mediaId : null, $releaseDay, $injectId]);
                saveInjectSupport($pdo, $injectId, (array)($_POST['required_positions'] ?? []), (int)($_POST['news_item_id'] ?? 0), (string)($_POST['document_url'] ?? ''));
                logActivity($pdo, 'map_inject_updated', 'Map inject updated: ' . $title, $description, $user, 'public/post_inject.php');
                $message = 'Map inject updated.';
            } catch (Throwable $e) {
                $message = $e->getMessage();
                $messageClass = 'error';
            }
        }
    } elseif ($action === 'csv') {
        try {
            $handle = fopen(uploadedCsvPath($_FILES['inject_csv'] ?? []), 'r');
            if ($handle === false) {
                throw new RuntimeException('The CSV file could not be read.');
            }

            $header = fgetcsv($handle, null, ',', '"', '\\');
            if ($header === false) {
                throw new RuntimeException('The CSV file is empty.');
            }

            $indexes = [];
            foreach ($header as $index => $column) {
                $indexes[strtolower(trim((string)$column))] = $index;
            }

            foreach (['title', 'description'] as $requiredColumn) {
                if (!isset($indexes[$requiredColumn])) {
                    throw new RuntimeException('CSV must include title and description columns.');
                }
            }

            $inserted = 0;
            $stmt = $pdo->prepare('INSERT INTO map_injects (title, description, location, latitude, longitude, image_path, release_day) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $geocodeRequested = false;
            while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                $title = csvValue($row, $indexes, 'title');
                $description = csvValue($row, $indexes, 'description');
                $location = csvValue($row, $indexes, 'address');
                if ($location === '') {
                    $location = csvValue($row, $indexes, 'location');
                }
                $latitude = csvValue($row, $indexes, 'latitude');
                $longitude = csvValue($row, $indexes, 'longitude');
                $releaseDay = normalizeInjectReleaseDay(csvValue($row, $indexes, 'release_day') ?: csvValue($row, $indexes, 'day') ?: 1);
                $imagePath = csvValue($row, $indexes, 'image_path');
                if ($imagePath === '') {
                    $imagePath = csvValue($row, $indexes, 'image_url');
                }
                $imagePath = safeStoredResourcePath($imagePath);

                if ($title === '' || $description === '' || $location === '' || !validInjectCoordinates($latitude, $longitude)) {
                    continue;
                }

                $latValue = normalizeCoordinatePair($latitude, $longitude)[0];
                $lngValue = normalizeCoordinatePair($latitude, $longitude)[1];
                if ($latValue === null || $lngValue === null) {
                  $geocodeRequested = true;
                  [$latValue, $lngValue] = resolveInjectCoordinates($location, $latValue, $lngValue);
                  usleep(1100000);
                }

                $stmt->execute([
                    $title,
                    $description,
                    $location,
                  $latValue,
                  $lngValue,
                    $imagePath,
                    $releaseDay,
                ]);
                saveInjectSupport($pdo, (int)$pdo->lastInsertId(), explode(';', csvValue($row, $indexes, 'required_roles')), (int)csvValue($row, $indexes, 'article_id'), (string)(safeStoredResourcePath(csvValue($row, $indexes, 'document_url')) ?? ''));
                $inserted++;
            }
            fclose($handle);

            if ($inserted > 0) {
                logActivity($pdo, 'map_inject_imported', $inserted . ' map inject' . ($inserted === 1 ? '' : 's') . ' imported', null, $user, 'public/post_inject.php');
            }
            $message = $inserted . ' map inject' . ($inserted === 1 ? '' : 's') . ' imported.' . ($geocodeRequested ? ' Coordinates were saved for address-based incidents when available.' : '');
        } catch (Throwable $e) {
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
            }
            $message = $e->getMessage();
            $messageClass = 'error';
        }
    } else {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $latitude = trim($_POST['latitude'] ?? '');
        $longitude = trim($_POST['longitude'] ?? '');
        $releaseDay = normalizeInjectReleaseDay($_POST['release_day'] ?? 1);
        $addToTimeline = !empty($_POST['add_to_timeline']);
        $mediaId = (int)($_POST['media_id'] ?? 0);
        $validCoordinates = validInjectCoordinates($latitude, $longitude);
        $latValue = $validCoordinates ? normalizeCoordinatePair($latitude, $longitude)[0] : null;
        $lngValue = $validCoordinates ? normalizeCoordinatePair($latitude, $longitude)[1] : null;
        $imagePath = null;

        if ($title !== '' && $description !== '' && $location !== '' && $validCoordinates) {
            try {
                $imagePath = storeInjectUpload($_FILES['image'] ?? []);
                if ($imagePath === null && $mediaId > 0) {
                    $mediaStmt = $pdo->prepare('SELECT file_path FROM media_library WHERE id = ? LIMIT 1');
                    $mediaStmt->execute([$mediaId]);
                    $imagePath = $mediaStmt->fetchColumn() ?: null;
                }

                  [$latValue, $lngValue] = resolveInjectCoordinates($location, $latValue, $lngValue);

                $stmt = $pdo->prepare('INSERT INTO map_injects (title, description, location, latitude, longitude, image_path, media_id, release_day) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$title, $description, $location, $latValue, $lngValue, $imagePath, $mediaId > 0 ? $mediaId : null, $releaseDay]);
                saveInjectSupport($pdo, (int)$pdo->lastInsertId(), (array)($_POST['required_positions'] ?? []), (int)($_POST['news_item_id'] ?? 0), (string)($_POST['document_url'] ?? ''));
                if ($addToTimeline) {
                    $coordinateText = $latValue !== null && $lngValue !== null ? ' (' . $latValue . ', ' . $lngValue . ')' : '';
                    $timelineDescription = $description . ' Location: ' . $location . $coordinateText . '.';
                    addTimelineEvent($pdo, 'Map inject posted: ' . $title, $timelineDescription);
                    logActivity($pdo, 'timeline_event', 'Timeline event added: Map inject posted: ' . $title, $timelineDescription, $user, 'public/timeline.php');
                }
                notifyMapInjectPublished($pdo, $title, $user);
                $message = 'Map inject published.';
            } catch (Throwable $e) {
                $message = $e->getMessage();
                $messageClass = 'error';
            }
        } else {
            $message = 'Please complete title, description, address/location, and provide either valid coordinates or leave both coordinate fields blank.';
            $messageClass = 'error';
        }
    }
}

  try {
    generateMapIntensityKml($pdo);
  } catch (Throwable $e) {
    // Map data remains usable if the optional overlay cannot be written.
  }

$stmt = $pdo->query('SELECT * FROM map_injects ORDER BY release_day ASC, created_at DESC');
$injects = $stmt->fetchAll();
$mediaItems = $pdo->query('SELECT id, title, file_path FROM media_library ORDER BY created_at DESC')->fetchAll();
$supportPositions = simulationPositions($pdo);
$supportNews = $pdo->query('SELECT id, headline, release_day FROM news_items ORDER BY release_day ASC, headline ASC')->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Manage Map Incidents</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Manage Map Incidents</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="grid">
      <form method="post" class="card" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="csv">
        <h2>Import CSV</h2>
        <p class="form-note">Columns: title, description, address or location, release_day, optional latitude, longitude, image_path, required_roles (separated by semicolons), article_id, document_url.</p>
        <p>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/post_inject.php?download=template')) ?>">Download CSV Template</a>
          <a class="button-link" href="<?= htmlspecialchars(appUrl('public/post_inject.php?download=injects')) ?>">Download All Incidents CSV</a>
        </p>
        <label>CSV file</label>
        <input type="file" name="inject_csv" accept=".csv,text/csv" required>
        <button type="submit">Import Incidents</button>
      </form>
      <form method="post" class="card">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="geocode_missing">
        <h2>Prepare Existing Map Data</h2>
        <p class="form-note">Find and store coordinates for older incidents that only have an address. This is a one-time operation and may take a moment for larger schedules.</p>
        <button type="submit">Geocode Missing Coordinates</button>
      </form>
    </section>

    <form method="post" class="card" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="create">
      <h2>Add Map Incident</h2>
      <label>Title</label>
      <input type="text" name="title" required>
      <label>Description</label>
      <textarea name="description" rows="5" required></textarea>
      <label>Address or location</label>
      <input type="text" name="location" placeholder="1 Times Square, New York, NY" required>
      <label>Release day</label>
      <select name="release_day">
        <?php for ($day = 1; $day <= 5; $day++): ?>
          <option value="<?= $day ?>">Day <?= $day ?></option>
        <?php endfor; ?>
      </select>
      <label>Latitude</label>
      <input type="number" name="latitude" step="0.0000001" min="-90" max="90" placeholder="Optional">
      <label>Longitude</label>
      <input type="number" name="longitude" step="0.0000001" min="-180" max="180" placeholder="Optional">
      <label>Incident image</label>
      <input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp">
      <label>Or select from media library</label>
      <select name="media_id">
        <option value="">No library image</option>
        <?php foreach ($mediaItems as $media): ?>
          <option value="<?= (int)$media['id'] ?>"><?= htmlspecialchars($media['title']) ?></option>
        <?php endforeach; ?>
      </select>
      <?= injectSupportFieldsHtml($supportPositions, $supportNews, null, 'new') ?>
      <label class="checkbox-row">
        <input type="checkbox" name="add_to_timeline" value="1" checked>
        Add incident to timeline
      </label>
      <button type="submit">Publish Incident</button>
    </form>

    <section class="card">
      <h2>Map Incident Schedule</h2>
      <div class="schedule-list">
        <?php if (!$injects): ?><p class="empty-state">No map incidents have been scheduled.</p><?php endif; ?>
        <?php foreach ($injects as $inject): ?>
          <article class="manage-row">
            <div class="manage-summary">
              <?php if (!empty($inject['image_path'])): ?>
                <img src="<?= htmlspecialchars(appResourceUrl($inject['image_path'])) ?>" alt="<?= htmlspecialchars($inject['title']) ?>">
              <?php endif; ?>
              <div>
                <strong><?= htmlspecialchars($inject['title']) ?></strong>
                <p><?= htmlspecialchars($inject['description']) ?></p>
                <small>
                  Day <?= (int)$inject['release_day'] ?> · <?= htmlspecialchars($inject['location']) ?>
                  <?= injectHasMapLocation($inject) ? ' · ' . htmlspecialchars($inject['latitude']) . ', ' . htmlspecialchars($inject['longitude']) : '' ?>
                </small>
                <?php if (!injectHasMapLocation($inject)): ?>
                  <p class="location-warning"><strong>Not placed on the map:</strong> <?= htmlspecialchars(injectMissingLocationReason($inject)) ?> Add latitude and longitude under Edit.</p>
                <?php endif; ?>
              </div>
              <div class="manage-actions">
                <form method="post">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="update_day">
                  <input type="hidden" name="inject_id" value="<?= (int)$inject['id'] ?>">
                  <select name="release_day">
                    <?php for ($day = 1; $day <= 5; $day++): ?>
                      <option value="<?= $day ?>" <?= (int)$inject['release_day'] === $day ? 'selected' : '' ?>>Day <?= $day ?></option>
                    <?php endfor; ?>
                  </select>
                  <button type="submit">Update Day</button>
                </form>
                <details class="inline-edit-toggle">
                  <summary>Edit</summary>
                </details>
                <?php if (($user['role'] ?? '') === 'admin'): ?>
                  <a href="<?= htmlspecialchars(appUrl('public/observer_notes.php?target_type=inject&target_id=' . (int)$inject['id'])) ?>">Observer Note</a>
                <?php endif; ?>
                <?php if (empty($inject['is_cleared'])): ?>
                  <form method="post" onsubmit="return confirm('Clear this incident from the live map and incident board?');">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="clear">
                    <input type="hidden" name="inject_id" value="<?= (int)$inject['id'] ?>">
                    <button type="submit">Clear Incident</button>
                  </form>
                <?php else: ?>
                  <small class="status-badge status-accepted">Cleared<?= !empty($inject['cleared_by_name']) ? ' by ' . htmlspecialchars($inject['cleared_by_name']) : '' ?></small>
                <?php endif; ?>
                <form method="post" onsubmit="return confirm('Remove this map incident from the live map?');">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="inject_id" value="<?= (int)$inject['id'] ?>">
                  <button type="submit" class="danger-button">Remove</button>
                </form>
              </div>
            </div>
            <form method="post" class="manage-edit-form" enctype="multipart/form-data">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="update">
              <input type="hidden" name="inject_id" value="<?= (int)$inject['id'] ?>">
              <div class="edit-grid">
                <label>Title
                  <input type="text" name="title" value="<?= htmlspecialchars($inject['title']) ?>" required>
                </label>
                <label>Address or location
                  <input type="text" name="location" value="<?= htmlspecialchars($inject['location']) ?>" required>
                </label>
                <label>Release day
                  <select name="release_day">
                    <?php for ($day = 1; $day <= 5; $day++): ?>
                      <option value="<?= $day ?>" <?= (int)$inject['release_day'] === $day ? 'selected' : '' ?>>Day <?= $day ?></option>
                    <?php endfor; ?>
                  </select>
                </label>
                <label>Latitude
                  <input type="number" name="latitude" step="0.0000001" min="-90" max="90" value="<?= htmlspecialchars($inject['latitude'] ?? '') ?>" placeholder="Optional">
                </label>
                <label>Longitude
                  <input type="number" name="longitude" step="0.0000001" min="-180" max="180" value="<?= htmlspecialchars($inject['longitude'] ?? '') ?>" placeholder="Optional">
                </label>
                <label>Image path or URL
                  <input type="text" name="image_path" value="<?= htmlspecialchars($inject['image_path'] ?? '') ?>" placeholder="Optional">
                </label>
                <label>Media library image
                  <select name="media_id">
                    <option value="">No library image</option>
                    <?php foreach ($mediaItems as $media): ?>
                      <option value="<?= (int)$media['id'] ?>" <?= (int)($inject['media_id'] ?? 0) === (int)$media['id'] ? 'selected' : '' ?>><?= htmlspecialchars($media['title']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
              </div>
              <label>Description</label>
              <textarea name="description" rows="4" required><?= htmlspecialchars($inject['description']) ?></textarea>
              <label>Replace image upload</label>
              <input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp">
              <label class="checkbox-row">
                <input type="checkbox" name="clear_image" value="1">
                Clear current image
              </label>
              <?= injectSupportFieldsHtml($supportPositions, $supportNews, $inject, (string)(int)$inject['id']) ?>
              <button type="submit">Save Changes</button>
            </form>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  </main>
  <script>
    document.querySelectorAll('.inline-edit-toggle').forEach(toggle => {
      toggle.addEventListener('toggle', () => {
        const row = toggle.closest('.manage-row');
        const form = row ? row.querySelector('.manage-edit-form') : null;
        if (form) {
          form.classList.toggle('open', toggle.open);
        }
      });
    });
  </script>
</body>
</html>
