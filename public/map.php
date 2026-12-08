<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/url.php';

header('Location: ' . appUrl('public/map_live.php'));
exit;
