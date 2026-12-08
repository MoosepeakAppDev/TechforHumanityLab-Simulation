<?php
if (!function_exists('appBasePath')) {
function appBasePath() {
    if (defined('BASE_URL') && is_string(BASE_URL) && BASE_URL !== '') {
        $base = trim((string) BASE_URL);
        if (preg_match('#^https?://#i', $base)) {
            $parts = parse_url($base);
            $base = $parts['path'] ?? '/';
        }
        $base = rtrim($base, '/');
        return $base === '' || $base === '/' ? '' : $base;
    }

    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $scriptDir = dirname($scriptName);
    if ($scriptDir === '.' || $scriptDir === '/' || $scriptDir === '\\') {
        return '';
    }

    if (basename($scriptDir) === 'public') {
        $scriptDir = dirname($scriptDir);
    }

    return rtrim($scriptDir, '/');
}
}

if (!function_exists('appUrl')) {
function appUrl($path = '') {
    $base = appBasePath();
    $path = ltrim($path, '/');
    if ($path === '') {
        return $base === '' ? '/' : $base . '/';
    }
    return ($base === '' ? '/' : $base . '/') . $path;
}
}

if (!function_exists('assetUrl')) {
function assetUrl($path) {
    return appUrl('assets/' . ltrim($path, '/'));
}
}

if (!function_exists('appResourceUrl')) {
function appResourceUrl($path) {
    $path = (string)$path;
    if (function_exists('safeStoredResourcePath')) {
        $safePath = safeStoredResourcePath($path);
        if ($safePath === null) {
            return '';
        }
        $path = $safePath;
    } elseif (preg_match('#^(?:javascript|data|vbscript):#i', $path) || strpos($path, '..') !== false) {
        return '';
    }

    if (preg_match('#^https://#i', $path)) {
        return $path;
    }

    return appUrl($path);
}
}
