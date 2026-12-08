<?php
// Incident (map inject) helpers.

/** Parses one coordinate, accepting Unicode minus signs and decimal commas from spreadsheets. */
function parseCoordinate($value): ?float {
    if ($value === null) {
        return null;
    }
    $value = trim(str_replace(["\u{2212}", "\u{2013}", "\u{2014}", "\u{00A0}", ' '], ['-', '-', '-', '', ''], (string)$value));
    if ($value === '') {
        return null;
    }
    if (substr_count($value, ',') === 1 && strpos($value, '.') === false) {
        $value = str_replace(',', '.', $value);
    }
    return is_numeric($value) ? (float)$value : null;
}

/**
 * Returns [latitude, longitude] only when both are present and valid, otherwise
 * [null, null]. Storing half a coordinate (as some imports did) left incidents
 * listed everywhere but missing from the map.
 */
function normalizeCoordinatePair($latitude, $longitude): array {
    $lat = parseCoordinate($latitude);
    $lng = parseCoordinate($longitude);
    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
        return [null, null];
    }
    return [$lat, $lng];
}

function injectHasMapLocation(array $inject): bool {
    [$lat] = normalizeCoordinatePair($inject['latitude'] ?? null, $inject['longitude'] ?? null);
    return $lat !== null;
}

/** Why an incident is not on the map, for the "Not on the map" list. */
function injectMissingLocationReason(array $inject): string {
    $hasLat = parseCoordinate($inject['latitude'] ?? null) !== null;
    $hasLng = parseCoordinate($inject['longitude'] ?? null) !== null;
    if ($hasLat xor $hasLng) {
        return 'Only one coordinate is recorded.';
    }
    if ($hasLat && $hasLng) {
        return 'The recorded coordinates are not valid.';
    }
    return trim((string)($inject['location'] ?? '')) === '' ? 'No address or coordinates were provided.' : 'Only an address is recorded; it could not be placed automatically.';
}

/** Roles an incident needs (its required collaborators). */
function injectRequiredPositions(array $inject): array {
    return array_values(array_filter(array_map('trim', explode(';', (string)($inject['required_positions'] ?? '')))));
}

/** Saves an incident's required roles, supporting article and supporting document. */
function saveInjectSupport(PDO $pdo, int $injectId, array $requiredPositions, int $newsItemId, string $documentUrl): void {
    $valid = simulationPositions($pdo);
    $requiredPositions = array_values(array_unique(array_filter(array_map('trim', $requiredPositions), static fn($p) => in_array($p, $valid, true))));
    if ($newsItemId > 0) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM news_items WHERE id = ?');
        $check->execute([$newsItemId]);
        if ((int)$check->fetchColumn() === 0) {
            $newsItemId = 0;
        }
    }
    $documentUrl = trim($documentUrl);
    $document = $documentUrl === '' ? null : safeStoredResourcePath($documentUrl);
    if ($documentUrl !== '' && $document === null) {
        throw new RuntimeException('Supporting documents must be an https:// link or a file from the media library.');
    }
    $stmt = $pdo->prepare('UPDATE map_injects SET required_positions = ?, news_item_id = ?, document_url = ? WHERE id = ?');
    $stmt->execute([$requiredPositions ? implode('; ', $requiredPositions) : null, $newsItemId > 0 ? $newsItemId : null, $document, $injectId]);
}

/** Released, active incident by id (null when unreleased, cleared or missing). */
function releasedInject(PDO $pdo, int $injectId, int $currentDay, bool $includeCleared = false): ?array {
    $stmt = $pdo->prepare('SELECT mi.*, ni.headline AS article_headline FROM map_injects mi LEFT JOIN news_items ni ON ni.id = mi.news_item_id AND ni.release_day <= ? WHERE mi.id = ? AND mi.release_day <= ?' . ($includeCleared ? '' : ' AND mi.is_cleared = 0') . ' LIMIT 1');
    $stmt->execute([$currentDay, $injectId, $currentDay]);
    return $stmt->fetch() ?: null;
}

/**
 * Released, active incidents split into those that need one of the user's roles
 * and the rest. Incidents with no required roles are "open to all".
 */
function userIncidents(PDO $pdo, array $user, int $currentDay): array {
    $stmt = $pdo->prepare('SELECT mi.*, ni.headline AS article_headline FROM map_injects mi LEFT JOIN news_items ni ON ni.id = mi.news_item_id AND ni.release_day <= ? WHERE mi.release_day <= ? AND mi.is_cleared = 0 AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized")) ORDER BY mi.release_day DESC, mi.created_at DESC');
    $stmt->execute([$currentDay, $currentDay]);
    $mine = array_map('strtolower', userPositionNames($pdo, $user));
    $groups = ['mine' => [], 'open' => [], 'other' => []];
    foreach ($stmt->fetchAll() as $inject) {
        $required = array_map('strtolower', injectRequiredPositions($inject));
        if (!$required) {
            $groups['open'][] = $inject;
        } elseif (array_intersect($required, $mine)) {
            $groups['mine'][] = $inject;
        } else {
            $groups['other'][] = $inject;
        }
    }
    return $groups;
}

/** Links to an incident's supporting article and document. */
function injectSupportLinksHtml(array $inject): string {
    $links = [];
    if (!empty($inject['news_item_id']) && !empty($inject['article_headline'])) {
        $links[] = '<a href="' . htmlspecialchars(appUrl('public/news_article.php?id=' . (int)$inject['news_item_id']), ENT_QUOTES, 'UTF-8') . '">Supporting article: ' . htmlspecialchars((string)$inject['article_headline'], ENT_QUOTES, 'UTF-8') . '</a>';
    }
    $document = safeStoredResourcePath($inject['document_url'] ?? null);
    if ($document !== null) {
        $links[] = '<a href="' . htmlspecialchars(appResourceUrl($document), ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Supporting document<span class="visually-hidden"> (opens in a new tab)</span></a>';
    }
    return $links ? '<p class="incident-sources">' . implode(' · ', $links) . '</p>' : '';
}

/**
 * The incident summary kept beside the report editor (sticky on wide screens),
 * so the description and required collaborators stay visible while writing.
 */
function incidentPanelHtml(PDO $pdo, array $inject): string {
    $required = injectRequiredPositions($inject);
    $holders = $required ? userIdsHoldingPositions($pdo, $required) : [];
    $html = '<aside class="incident-panel" aria-labelledby="incident-panel-title">';
    $html .= '<p class="dashboard-eyebrow">Responding to</p>';
    $html .= '<h2 id="incident-panel-title">' . htmlspecialchars((string)$inject['title'], ENT_QUOTES, 'UTF-8') . '</h2>';
    $html .= '<p class="form-note">Day ' . (int)$inject['release_day'] . (trim((string)$inject['location']) !== '' ? ' · ' . htmlspecialchars((string)$inject['location'], ENT_QUOTES, 'UTF-8') : '') . '</p>';
    $html .= '<div class="incident-panel-body">' . nl2br(htmlspecialchars((string)$inject['description'], ENT_QUOTES, 'UTF-8')) . '</div>';
    $html .= '<h3>Required collaborators</h3>';
    if (!$required) {
        $html .= '<p class="form-note">None specified.</p>';
    } else {
        $html .= '<ul class="required-roles compact">';
        foreach ($required as $position) {
            $vacant = !in_array($position, $holders, true);
            $html .= '<li data-required-position="' . htmlspecialchars($position, ENT_QUOTES, 'UTF-8') . '"><span>' . htmlspecialchars($position, ENT_QUOTES, 'UTF-8') . ($vacant ? ' <small>(vacant)</small>' : '') . '</span> <span class="tag-state" data-tag-state>Not tagged</span></li>';
        }
        $html .= '</ul>';
    }
    $html .= injectSupportLinksHtml($inject);
    $html .= '<p><a href="' . htmlspecialchars(appUrl('public/incident.php?id=' . (int)$inject['id']), ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Open incident page<span class="visually-hidden"> (opens in a new tab)</span></a></p>';
    return $html . '</aside>';
}
