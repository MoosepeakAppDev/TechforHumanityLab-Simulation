<?php
session_start();
require __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/url.php';

header('Location: ' . appUrl('public/map_live.php'));
exit;
