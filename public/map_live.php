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

$stmt = $pdo->prepare('SELECT mi.*, ni.headline AS article_headline FROM map_injects mi LEFT JOIN news_items ni ON ni.id = mi.news_item_id AND ni.release_day <= mi.release_day WHERE mi.release_day <= ? AND mi.is_cleared = 0 AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized")) ORDER BY mi.release_day DESC, mi.created_at DESC');
$stmt->execute([$currentDay]);
$injects = $stmt->fetchAll();
if (($user['role'] ?? '') === 'student' && $injects) {
    recordStudentTaskEvent($pdo, $user, 'map_viewed', $currentDay);
    $readStmt = $pdo->prepare('INSERT INTO incident_reads (user_id, inject_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE read_at = CURRENT_TIMESTAMP');
    foreach ($injects as $inject) {
        $readStmt->execute([(int)$user['id'], (int)$inject['id']]);
    }
}
$injectPoints = array_values(array_map(static function ($inject) {
    [$lat, $lng] = normalizeCoordinatePair($inject['latitude'] ?? null, $inject['longitude'] ?? null);
    return [
      'id' => (int)$inject['id'],
        'title' => $inject['title'],
        'description' => $inject['description'],
        'location' => $inject['location'],
        'releaseDay' => (int)$inject['release_day'],
        'imageUrl' => !empty($inject['image_path']) ? appResourceUrl($inject['image_path']) : null,
        'lat' => $lat,
        'lng' => $lng,
    ];
}, $injects));
// Incidents without a usable location are listed explicitly, so every released
// incident is visible either as a pin or in "Not on the map".
$unlocatedInjects = array_values(array_filter($injects, static fn($inject) => !injectHasMapLocation($inject)));
$canManageInjects = in_array($user['role'] ?? '', ['admin', 'red_team'], true);
// All incidents stay on the map; the card list below it is paginated.
$cardsPerPage = 12;
$cardPageCount = max(1, (int)ceil(count($injects) / $cardsPerPage));
$cardPage = max(1, min($cardPageCount, (int)($_GET['page'] ?? 1)));
$cardInjects = array_slice($injects, ($cardPage - 1) * $cardsPerPage, $cardsPerPage);
$canSubmitReport = true;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Live Incident Map</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
  <style>
    #map { height: 630px; border-radius: 10px; margin-bottom: 1rem; }
    @media (max-width: 720px) {
      #map { height: 480px; }
    }
    @media (max-width: 420px) {
      #map { height: 360px; }
    }
    .incident-flag {
      position: relative;
      width: 28px;
      height: 32px;
    }
    .incident-flag::before {
      content: '';
      position: absolute;
      left: 8px;
      top: 4px;
      width: 3px;
      height: 28px;
      background: #102033;
      border-radius: 2px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.35);
    }
    .incident-flag::after {
      content: '';
      position: absolute;
      left: 11px;
      top: 2px;
      width: 18px;
      height: 14px;
      background: #e43d30;
      clip-path: polygon(0 0, 100% 0, 78% 50%, 100% 100%, 0 100%);
      border: 1px solid rgba(255,255,255,0.8);
      box-shadow: 0 2px 5px rgba(0,0,0,0.25);
    }
    .inject-popup {
      max-width: 260px;
      color: #102033;
    }
    .inject-popup h3 {
      margin: 0 0 0.35rem;
      font-size: 1rem;
    }
    .inject-popup p {
      margin: 0.35rem 0;
    }
    .inject-popup img {
      display: block;
      width: 100%;
      max-height: 160px;
      object-fit: cover;
      border-radius: 6px;
      margin-top: 0.5rem;
    }
    .map-intensity-legend {
      display: flex;
      align-items: center;
      gap: 0.45rem;
      margin: -0.35rem 0 1rem;
      color: #dce8f6;
      font-size: 0.85rem;
    }
    .map-intensity-legend i {
      display: inline-block;
      width: 0.85rem;
      height: 0.85rem;
      border-radius: 50%;
      background: rgba(242, 110, 52, 0.48);
      border: 1px solid rgba(255, 218, 120, 0.8);
      box-shadow: 0 0 0.7rem rgba(242, 110, 52, 0.35);
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Live Incident Map</h1>
      <p>Released through day <?= (int)$currentDay ?></p>
    </div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <p class="form-note">Address-only incidents are geocoded when the map loads. Latitude and longitude are still the most reliable option for live play.</p>
    <div id="map"></div>
    <p class="map-intensity-legend"><i aria-hidden="true"></i> Incident area intensity increases with later scenario days; overlapping areas deepen.</p>
    <p class="map-summary" role="status"><?= count($injects) ?> active incident<?= count($injects) === 1 ? '' : 's' ?> · <span data-on-map-count><?= count($injects) - count($unlocatedInjects) ?></span> on the map · <span data-unlocated-count><?= count($unlocatedInjects) ?></span> without a map location</p>
    <section id="unlocated-incidents" class="card unlocated-incidents" aria-labelledby="unlocated-heading" <?= $unlocatedInjects ? '' : 'hidden' ?>>
      <h2 id="unlocated-heading">Not on the map (<span data-unlocated-count><?= count($unlocatedInjects) ?></span>)</h2>
      <p class="form-note">These incidents are active but have no usable map location. Address-only incidents are placed automatically when possible.</p>
      <ul class="unlocated-list">
        <?php foreach ($unlocatedInjects as $inject): ?>
          <li data-inject-id="<?= (int)$inject['id'] ?>">
            <strong><?= htmlspecialchars($inject['title']) ?></strong>
            <span>Day <?= (int)$inject['release_day'] ?><?= trim((string)$inject['location']) !== '' ? ' · ' . htmlspecialchars($inject['location']) : '' ?></span>
            <small><?= htmlspecialchars(injectMissingLocationReason($inject)) ?></small>
            <span class="inline-actions">
              <a href="<?= htmlspecialchars(appUrl('public/submit_report.php?inject_id=' . (int)$inject['id'])) ?>">Submit report</a>
              <?php if ($canManageInjects): ?><a href="<?= htmlspecialchars(appUrl('public/post_inject.php')) ?>">Add location</a><?php endif; ?>
            </span>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <h2 id="incident-cards">Active incidents</h2>
    <div class="grid incident-card-grid">
      <?php if (!$injects): ?><p class="empty-state">No map injects have been released for this simulation day.</p><?php endif; ?>
      <?php foreach ($cardInjects as $inject): ?>
        <article class="card">
          <h3><?= htmlspecialchars($inject['title']) ?></h3>
          <p><?= htmlspecialchars($inject['description']) ?></p>
          <small>Day <?= (int)$inject['release_day'] ?> · <?= htmlspecialchars($inject['location']) ?></small>
          <?= injectSupportLinksHtml($inject) ?>
          <p class="inline-actions"><a class="button-link" href="<?= htmlspecialchars(appUrl('public/submit_report.php?inject_id=' . (int)$inject['id'])) ?>">Submit report for this incident</a> <a href="<?= htmlspecialchars(appUrl('public/incident.php?id=' . (int)$inject['id'])) ?>">Incident details</a></p>
          <?php if (!empty($inject['image_path'])): ?>
            <img class="inject-image" src="<?= htmlspecialchars(appResourceUrl($inject['image_path'])) ?>" alt="<?= htmlspecialchars($inject['title']) ?>" loading="lazy" decoding="async">
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
    <?php if ($cardPageCount > 1): ?>
      <nav class="pager" aria-label="Incident pages">
        <?php if ($cardPage > 1): ?><a href="<?= htmlspecialchars(appUrl('public/map_live.php?page=' . ($cardPage - 1) . '#incident-cards')) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $cardPage ?> of <?= $cardPageCount ?></span>
        <?php if ($cardPage < $cardPageCount): ?><a href="<?= htmlspecialchars(appUrl('public/map_live.php?page=' . ($cardPage + 1) . '#incident-cards')) ?>">Next</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  </main>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script>
    // Canvas renderer: the incident-area circles/polygons were hundreds of SVG nodes.
    const map = L.map('map', { preferCanvas: true }).setView([40.7128, -74.0060], 11);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);

    const points = <?= json_encode($injectPoints, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const canSubmitReport = <?= $canSubmitReport ? 'true' : 'false' ?>;
    const intensityOverlayUrl = <?= json_encode(appUrl('assets/uploads/map-injects/intensity-overlay.kml')) ?>;
    const flagIcon = L.divIcon({
      className: '',
      html: '<span class="incident-flag" aria-hidden="true"></span>',
      iconSize: [28, 32],
      iconAnchor: [9, 32],
      popupAnchor: [8, -28]
    });
    const fallbackIntensityLayers = [];
    const addIntensityArea = (point, lat, lng) => {
      const intensity = Math.max(1, Math.min(5, Number(point.releaseDay) || 1));
      const progress = (intensity - 1) / 4;
      const hue = 48 - (progress * 38);
      const radius = 260 + (intensity * 150);
      const layer = L.circle([lat, lng], {
        radius,
        color: `hsl(${hue} 88% 56%)`,
        weight: 1.5,
        opacity: 0.48,
        fillColor: `hsl(${hue} 88% 56%)`,
        fillOpacity: 0.1 + (progress * 0.09),
        interactive: false
      }).addTo(map);
      fallbackIntensityLayers.push(layer);
    };
    const escapeHtml = value => String(value).replace(/[&<>"']/g, char => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#039;'
    }[char]));

    const addMarker = (point, lat, lng) => {
      addIntensityArea(point, lat, lng);
      const image = point.imageUrl ? `<img src="${escapeHtml(point.imageUrl)}" alt="${escapeHtml(point.title)}" loading="lazy">` : '';
      const reportLink = (canSubmitReport ? `<p><a href="<?= htmlspecialchars(appUrl('public/submit_report.php')) ?>?inject_id=${encodeURIComponent(point.id)}">Submit report for this incident</a></p>` : '')
        + `<p><a href="<?= htmlspecialchars(appUrl('public/incident.php')) ?>?id=${encodeURIComponent(point.id)}">Incident details</a></p>`;
      const popup = `
        <div class="inject-popup">
          <h3>${escapeHtml(point.title)}</h3>
          <p>${escapeHtml(point.description)}</p>
          <small>Day ${escapeHtml(point.releaseDay)} · ${escapeHtml(point.location)}</small>
          ${reportLink}
          ${image}
        </div>
      `;
      L.marker([lat, lng], { icon: flagIcon }).addTo(map).bindPopup(popup);
      return [lat, lng];
    };

    const loadIntensityOverlay = () => fetch(intensityOverlayUrl)
      .then(response => response.ok ? response.text() : Promise.reject(new Error('Intensity overlay unavailable')))
      .then(kmlText => {
        const document = new DOMParser().parseFromString(kmlText, 'application/xml');
        if (document.querySelector('parsererror')) {
          throw new Error('Invalid intensity overlay');
        }
        Array.from(document.getElementsByTagNameNS('*', 'Polygon')).forEach(polygon => {
          const coordinateNode = polygon.getElementsByTagNameNS('*', 'coordinates')[0];
          const coordinates = coordinateNode?.textContent.trim().split(/\s+/).map(pair => {
            const [lng, lat] = pair.split(',').map(Number);
            return Number.isFinite(lat) && Number.isFinite(lng) ? [lat, lng] : null;
          }).filter(Boolean);
          if (coordinates?.length > 2) {
            const polyStyle = polygon.parentElement?.getElementsByTagNameNS('*', 'PolyStyle')[0];
            const style = polyStyle?.getElementsByTagNameNS('*', 'color')[0]?.textContent.trim() || 'aa1f7fff';
            const alpha = parseInt(style.slice(0, 2), 16) / 255;
            const blue = parseInt(style.slice(2, 4), 16);
            const green = parseInt(style.slice(4, 6), 16);
            const red = parseInt(style.slice(6, 8), 16);
            L.polygon(coordinates, {
              color: `rgb(${red} ${green} ${blue})`,
              weight: 1,
              opacity: Math.min(0.75, alpha + 0.15),
              fillColor: `rgb(${red} ${green} ${blue})`,
              fillOpacity: Math.min(0.52, alpha * 0.62),
              interactive: false
            }).addTo(map);
          }
        });
        fallbackIntensityLayers.forEach(layer => map.removeLayer(layer));
      })
      .catch(() => {});

    loadIntensityOverlay();

    const bounds = [];
    // An address-only incident placed by the geocoder leaves the "Not on the map" list.
    const markPlaced = point => {
      const item = document.querySelector(`#unlocated-incidents li[data-inject-id="${point.id}"]`);
      if (!item) {
        return;
      }
      item.remove();
      const remaining = document.querySelectorAll('#unlocated-incidents li').length;
      document.querySelectorAll('[data-unlocated-count]').forEach(node => { node.textContent = String(remaining); });
      document.querySelectorAll('[data-on-map-count]').forEach(node => { node.textContent = String(points.length - remaining); });
      document.getElementById('unlocated-incidents').hidden = remaining === 0;
    };
    const geocodeCacheKey = location => `sim-geocode:${location.trim().toLowerCase()}`;
    const geocodeAddress = point => {
      const cached = localStorage.getItem(geocodeCacheKey(point.location));
      if (cached) {
        try {
          const coordinates = JSON.parse(cached);
          if (Number.isFinite(coordinates.lat) && Number.isFinite(coordinates.lng)) {
            bounds.push(addMarker(point, coordinates.lat, coordinates.lng));
            markPlaced(point);
            return Promise.resolve();
          }
        } catch (error) {
          localStorage.removeItem(geocodeCacheKey(point.location));
        }
      }

      return fetch(`https://nominatim.openstreetmap.org/search?format=json&limit=1&q=${encodeURIComponent(point.location)}`)
      .then(response => response.ok ? response.json() : [])
      .then(results => {
        if (Array.isArray(results) && results.length > 0) {
          const lat = Number(results[0].lat);
          const lng = Number(results[0].lon);
          if (Number.isFinite(lat) && Number.isFinite(lng)) {
            localStorage.setItem(geocodeCacheKey(point.location), JSON.stringify({ lat, lng }));
            bounds.push(addMarker(point, lat, lng));
            markPlaced(point);
          }
        }
      })
      .catch(() => {});
    };

    const geocodeQueue = [];
    points.forEach(point => {
      if (point.lat !== null && point.lng !== null) {
        bounds.push(addMarker(point, point.lat, point.lng));
      } else if (point.location && point.location.trim() !== '') {
        geocodeQueue.push(point);
      }
    });

    if (bounds.length > 0) {
      map.fitBounds(bounds, { padding: [32, 32], maxZoom: 14 });
    }

    geocodeQueue.reduce((queue, point, index) => queue.then(() => {
      const wait = index === 0 ? Promise.resolve() : new Promise(resolve => setTimeout(resolve, 1100));
      return wait.then(() => geocodeAddress(point));
    }), Promise.resolve())
      .then(() => {
        if (geocodeQueue.length > 0 && bounds.length > 0) {
          map.fitBounds(bounds, { padding: [32, 32], maxZoom: 14 });
        }
      });
  </script>
</body>
</html>
