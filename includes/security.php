<?php
function sendSecurityHeaders(): void {
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://unpkg.com; style-src 'self' 'unsafe-inline' https://unpkg.com; img-src 'self' data: https:; connect-src 'self' https://nominatim.openstreetmap.org https://*.tile.openstreetmap.org; font-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");

    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

sendSecurityHeaders();

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . h(csrfToken()) . '">';
}

function verifyCsrfToken(): void {
    $token = (string)($_POST['csrf_token'] ?? '');
    if ($token === '' || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        exit('Invalid security token. Please go back, refresh the page, and try again.');
    }
}

function csvSafeCell($value): string {
    $value = (string)($value ?? '');
    if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
        return "'" . $value;
    }

    return $value;
}

function streamCsvHeaders(string $filename): void {
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

function csvRow($handle, array $row): void {
    fputcsv($handle, array_map('csvSafeCell', $row), ',', '"', '\\');
}

function safeUploadedImagePath(array $file, string $relativeUploadDir, int $maxBytes): ?string {
    if (empty($file['name'])) {
        return null;
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The image could not be uploaded.');
    }
    if (($file['size'] ?? 0) > $maxBytes) {
        throw new RuntimeException('Images must be ' . max(1, (int)floor($maxBytes / 1024 / 1024)) . ' MB or smaller.');
    }
    if (!is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('The uploaded image was not accepted.');
    }

    $tmpPath = (string)$file['tmp_name'];
    $imageInfo = getimagesize($tmpPath);
    $allowedTypes = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_GIF => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];
    if ($imageInfo === false || !isset($allowedTypes[$imageInfo[2]])) {
        throw new RuntimeException('Please upload a JPEG, PNG, GIF, or WebP image.');
    }

    $relativeUploadDir = trim($relativeUploadDir, '/');
    if ($relativeUploadDir === '' || strpos($relativeUploadDir, '..') !== false) {
        throw new RuntimeException('The upload directory is not valid.');
    }

    $uploadDir = dirname(__DIR__) . '/' . $relativeUploadDir;
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        throw new RuntimeException('The upload directory could not be created.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowedTypes[$imageInfo[2]];
    $destination = $uploadDir . '/' . $filename;
    if (!move_uploaded_file($tmpPath, $destination)) {
        throw new RuntimeException('The image could not be saved.');
    }
    @chmod($destination, 0644);

    return $relativeUploadDir . '/' . $filename;
}

function uploadedCsvPath(array $file, int $maxBytes = 2097152): string {
    if (empty($file['name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Please upload a CSV file.');
    }
    if (($file['size'] ?? 0) > $maxBytes) {
        throw new RuntimeException('CSV files must be ' . max(1, (int)floor($maxBytes / 1024 / 1024)) . ' MB or smaller.');
    }
    if (!is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        throw new RuntimeException('The uploaded CSV was not accepted.');
    }

    $name = strtolower((string)$file['name']);
    $mime = strtolower((string)($file['type'] ?? ''));
    $allowedMimes = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', ''];
    if (substr($name, -4) !== '.csv' && !in_array($mime, $allowedMimes, true)) {
        throw new RuntimeException('Please upload a CSV file.');
    }

    return (string)$file['tmp_name'];
}

function safeStoredResourcePath(?string $path): ?string {
    $path = trim((string)$path);
    if ($path === '') {
        return null;
    }
    if (preg_match('#^https://#i', $path)) {
        return $path;
    }
    if (preg_match('#^http://#i', $path)) {
        $parts = parse_url($path);
        $requestHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $baseHost = '';
        if (defined('BASE_URL') && is_string(BASE_URL) && BASE_URL !== '') {
            $baseParts = parse_url(BASE_URL);
            $baseHost = strtolower((string)($baseParts['host'] ?? ''));
            if (!empty($baseParts['port'])) {
                $baseHost .= ':' . (int)$baseParts['port'];
            }
        }
        $urlHost = strtolower((string)($parts['host'] ?? ''));
        if (!empty($parts['port'])) {
            $urlHost .= ':' . (int)$parts['port'];
        }
        if ($urlHost === '' || ($requestHost !== '' && $urlHost !== $requestHost) || ($requestHost === '' && $baseHost !== '' && $urlHost !== $baseHost)) {
            return null;
        }
        $path = (string)($parts['path'] ?? '');
    }
    if (preg_match('#^(?:javascript|data|vbscript):#i', $path)) {
        return null;
    }

    $basePath = function_exists('appBasePath') ? appBasePath() : '';
    if ($basePath !== '' && strpos($path, $basePath . '/') === 0) {
        $path = substr($path, strlen($basePath) + 1);
    }
    $path = ltrim($path, '/');
    if (strpos($path, '..') !== false) {
        return null;
    }

    $allowedPrefixes = [
        'assets/uploads/map-injects/',
        'assets/uploads/media-library/',
        'assets/uploads/profile-pictures/',
    ];
    foreach ($allowedPrefixes as $prefix) {
        if (strpos($path, $prefix) === 0) {
            return $path;
        }
    }

    return null;
}

function safeRelatedUrl(?string $path): ?string {
    $path = trim((string)$path);
    if ($path === '') {
        return null;
    }
    if (preg_match('#^(?:https?:)?//#i', $path) || preg_match('#^(?:javascript|data|vbscript):#i', $path)) {
        return null;
    }
    $path = ltrim($path, '/');
    if (strpos($path, '..') !== false) {
        return null;
    }
    if (!preg_match('#^(public|docs|assets)/[A-Za-z0-9._~/?=&%+-]+$#', $path)) {
        return null;
    }

    return $path;
}
