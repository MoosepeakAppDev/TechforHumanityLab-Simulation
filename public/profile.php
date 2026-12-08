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
$profileUserId = (int)($_GET['id'] ?? $user['id']);
if ($profileUserId <= 0) {
    $profileUserId = (int)$user['id'];
}
$isOwnProfile = $profileUserId === (int)$user['id'];

$stmt = $pdo->prepare('SELECT id, full_name, email, role, position, bio, location, profile_image_path FROM users WHERE id = ? AND is_suspended = 0 LIMIT 1');
$stmt->execute([$profileUserId]);
$profile = $stmt->fetch();

function profilePositionLabel(array $profile): string {
    if (($profile['role'] ?? '') === 'admin' && trim((string)($profile['position'] ?? '')) === '') {
        return 'Administrator account';
    }

    return trim((string)($profile['position'] ?? '')) ?: 'No simulation role assigned';
}

function profileInitials(string $name): string {
    $parts = preg_split('/\s+/', trim($name));
    $initials = '';
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        $initials .= strtoupper(substr($part, 0, 1));
        if (strlen($initials) >= 2) {
            break;
        }
    }

    return $initials ?: '?';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Profile</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1><?= htmlspecialchars($profile['full_name'] ?? 'Profile') ?></h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <?php if (!$profile): ?>
      <article class="card">
        <h2>Profile Not Available</h2>
        <p>This participant profile could not be found.</p>
        <p><a href="<?= htmlspecialchars(appUrl('public/roster.php')) ?>">Return to roster</a></p>
      </article>
    <?php else: ?>
      <div class="panel-heading">
        <h2><?= $isOwnProfile ? 'Your Profile' : 'Participant Profile' ?></h2>
        <a href="<?= htmlspecialchars(appUrl('public/roster.php')) ?>">Roster</a>
      </div>
      <?php if ($isOwnProfile): ?>
        <p class="profile-actions">
          <a href="<?= htmlspecialchars(appUrl('public/profile_edit.php')) ?>">Edit profile</a>
          <a href="<?= htmlspecialchars(appUrl('public/account_password.php')) ?>">Change password</a>
        </p>
      <?php endif; ?>
      <article class="card profile-card">
        <div class="profile-card-header">
          <?php if (!empty($profile['profile_image_path'])): ?>
            <img class="profile-photo" src="<?= htmlspecialchars(appResourceUrl($profile['profile_image_path'])) ?>" alt="<?= htmlspecialchars($profile['full_name']) ?> profile picture">
          <?php else: ?>
            <div class="profile-photo profile-photo-fallback" aria-hidden="true"><?= htmlspecialchars(profileInitials($profile['full_name'])) ?></div>
          <?php endif; ?>
          <div>
            <p><strong>Name:</strong> <?= htmlspecialchars($profile['full_name']) ?></p>
            <p><strong>Email:</strong> <?= htmlspecialchars($profile['email']) ?></p>
            <p><strong>Role:</strong> <?= htmlspecialchars($profile['role']) ?></p>
            <p><strong>Simulation role:</strong> <?= htmlspecialchars(profilePositionLabel($profile)) ?></p>
            <?php if (!empty($profile['location'])): ?><p><strong>Location:</strong> <?= htmlspecialchars($profile['location']) ?></p><?php endif; ?>
          </div>
        </div>
        <p><strong>Biography:</strong></p>
        <p><?= !empty($profile['bio']) ? nl2br(htmlspecialchars($profile['bio'])) : 'No biography added yet.' ?></p>
      </article>
    <?php endif; ?>
  </main>
</body>
</html>
