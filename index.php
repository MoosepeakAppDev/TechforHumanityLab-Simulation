<?php
$basePath = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
if ($basePath === '.' || $basePath === '/' || $basePath === '\\') {
    $basePath = '';
}

if (!file_exists(__DIR__ . '/.installed') || !file_exists(__DIR__ . '/includes/installed_config.php')) {
    $installUrl = ($basePath ? $basePath : '') . '/install.php';
    header('Location: ' . $installUrl);
    exit;
}

require __DIR__ . '/includes/installed_config.php';
require __DIR__ . '/public/home.php';
