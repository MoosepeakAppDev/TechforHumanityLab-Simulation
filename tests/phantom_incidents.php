<?php
// Step 1.6: every active incident is either on the map or in "Not on the map".
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

// Reproduce the production data: latitude stored but longitude missing.
$placed = TestEnv::inject('Placed fire');
$halfCoordinate = TestEnv::inject('Half coordinate', ['latitude' => 40.6234, 'longitude' => null, 'location' => 'Staten Island']);
$noLocation = TestEnv::inject('Nowhere', ['latitude' => null, 'longitude' => null, 'location' => '']);
$zeroZero = TestEnv::inject('Null island', ['latitude' => 0, 'longitude' => 0, 'location' => '']);
$future = TestEnv::inject('Future', ['release_day' => 3, 'latitude' => null, 'longitude' => null]);

$student = (new Browser())->login(TestEnv::user('Map Reader', 'student', 'Mayor'));
$student->get('public/map_live.php');
preg_match('/const points = (\[.*?\]);/s', $student->body, $m);
$points = array_column(json_decode($m[1], true), null, 'id');
check($points[$placed]['lat'] !== null, 'Valid incident gets a pin');
check($points[$halfCoordinate]['lat'] === null && $points[$halfCoordinate]['lng'] === null, 'Half a coordinate is not sent as a pin');
check($points[$zeroZero]['lat'] === null, '0,0 is treated as missing');
preg_match('/<section id="unlocated-incidents".*?<\/section>/s', $student->body, $section);
$section = $section[0] ?? '';
foreach ([[$halfCoordinate, 'Only one coordinate is recorded.'], [$noLocation, 'No address or coordinates were provided.'], [$zeroZero, 'The recorded coordinates are not valid.']] as [$id, $reason]) {
    check(str_contains($section, 'data-inject-id="' . $id . '"'), "Incident #$id appears under Not on the map");
}
check(str_contains($section, 'Only one coordinate is recorded.'), 'The reason is explained');
check(!str_contains($section, 'data-inject-id="' . $placed . '"'), 'Placed incidents are not listed as missing');
check(!str_contains($section, 'data-inject-id="' . $future . '"'), 'Unreleased incidents stay hidden');
check($student->contains('4 active incidents · <span data-on-map-count>1</span> on the map · <span data-unlocated-count>3</span> without a map location'), 'Summary accounts for every active incident');
check(!str_contains($section, 'Add location'), 'Students do not get the edit link');

$admin = (new Browser())->login(TestEnv::user('Map Admin', 'admin', ''));
$admin->get('public/map_live.php');
check($admin->contains('Add location'), 'Instructors get an Add location link');
$admin->get('public/post_inject.php');
check($admin->contains('Not placed on the map:'), 'Incident manager flags unplaced incidents');
$admin->get('public/home.php');
check($admin->contains('3 active incidents have no map location'), 'Dashboard map links to the missing list');

// Importers can no longer store half a coordinate; spreadsheet minus signs parse.
check(normalizeCoordinatePair('40.62', '') === [null, null], 'Half pair rejected');
check(normalizeCoordinatePair('40.62', "\u{2212}74.18") === [40.62, -74.18], 'Unicode minus sign accepted');
check(normalizeCoordinatePair('40,62', '-74,18') === [40.62, -74.18], 'Decimal commas accepted');
check(normalizeCoordinatePair('140', '-74') === [null, null], 'Out-of-range latitude rejected');

done('phantom_incidents');
