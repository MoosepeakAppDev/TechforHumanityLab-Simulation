<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireLogin();

$message = '';
$messageClass = 'success';

function removeProfileImage(?string $path): void {
    $path = safeStoredResourcePath($path);
    if ($path === null || strpos($path, 'assets/uploads/profile-pictures/') !== 0) {
        return;
    }

    $filePath = realpath(dirname(__DIR__) . '/' . $path);
    $uploadDir = realpath(dirname(__DIR__) . '/assets/uploads/profile-pictures');
    if ($filePath !== false && $uploadDir !== false && strpos($filePath, $uploadDir . DIRECTORY_SEPARATOR) === 0 && is_file($filePath)) {
        @unlink($filePath);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss_photo_prompt') {
    verifyCsrfToken();
    $pdo->prepare('UPDATE users SET photo_prompt_dismissed_at = NOW() WHERE id = ?')->execute([(int)$user['id']]);
    $returnTo = safeLoginRedirect('/' . ltrim((string)($_POST['return_to'] ?? ''), '/'));
    header('Location: ' . appUrl($returnTo ?? ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $bio = trim($_POST['bio'] ?? '');
    $location = trim($_POST['location'] ?? '');
    try {
        $stmt = $pdo->prepare('SELECT profile_image_path FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$user['id']]);
        $existingImagePath = $stmt->fetchColumn();
        $existingImagePath = $existingImagePath === false ? null : (string)$existingImagePath;

        $profileImagePath = safeUploadedImagePath($_FILES['profile_image'] ?? [], 'assets/uploads/profile-pictures', 2 * 1024 * 1024);
        if ($profileImagePath !== null) {
            $stmt = $pdo->prepare('UPDATE users SET bio = ?, location = ?, profile_image_path = ? WHERE id = ?');
            $stmt->execute([$bio, $location, $profileImagePath, (int)$user['id']]);
            removeProfileImage($existingImagePath);
        } else {
            $stmt = $pdo->prepare('UPDATE users SET bio = ?, location = ? WHERE id = ?');
            $stmt->execute([$bio, $location, (int)$user['id']]);
        }
        $user['bio'] = $bio;
        $user['location'] = $location;
        $_SESSION['user'] = $user;
        $message = 'Profile updated.';
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
        $messageClass = 'error';
    }
}

$stmt = $pdo->prepare('SELECT bio, location, profile_image_path FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$profile = $stmt->fetch();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Edit Profile</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Edit Profile</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="card">
      <?= csrfField() ?>
      <?php if (!empty($profile['profile_image_path'])): ?>
        <img class="profile-photo-preview" src="<?= htmlspecialchars(appResourceUrl($profile['profile_image_path'])) ?>" alt="Current profile picture">
      <?php endif; ?>
      <?php if (empty($profile['profile_image_path'])): ?>
        <?= avatarHtml(['full_name' => $user['full_name']], 'lg') ?>
        <p class="form-note">You are using the default avatar (your initials).</p>
      <?php endif; ?>
      <label for="profile-image">Profile picture (optional)</label>
      <input id="profile-image" type="file" name="profile_image" accept="image/jpeg,image/png,image/gif,image/webp">
      <p class="form-note">Upload a JPEG, PNG, GIF, or WebP image. Maximum size: 2 MB.</p>
      <label>Bio</label>
      <textarea name="bio" rows="5"><?= htmlspecialchars($profile['bio'] ?? '') ?></textarea>
      <label>Location</label>
      <input type="text" name="location" value="<?= htmlspecialchars($profile['location'] ?? '') ?>">
      <button type="submit">Save Profile</button>
    </form>
  </main>
</body>
</html>
