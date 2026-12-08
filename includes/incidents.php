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
