<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
$auth = new Auth(getDb());
$auth->logout();
require_once __DIR__ . '/../includes/url.php';
header('Location: ' . appUrl('public/login.php'));
exit;
