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
$messageClass = 'error';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $currentPassword = (string)($_POST['current_password'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$user['id']]);
    $passwordHash = (string)$stmt->fetchColumn();

    if ($passwordHash === '' || !password_verify($currentPassword, $passwordHash)) {
        $message = 'Current password is incorrect.';
    } elseif (strlen($password) < 12) {
        $message = 'Please choose a password with at least 12 characters.';
    } elseif ($password !== $confirmPassword) {
        $message = 'The password confirmation does not match.';
    } elseif (password_verify($password, $passwordHash)) {
        $message = 'Please choose a password different from your current password.';
    } else {
        $update = $pdo->prepare('UPDATE users SET password_hash = ?, force_password_change = 0 WHERE id = ?');
        $update->execute([password_hash($password, PASSWORD_DEFAULT), (int)$user['id']]);
        $_SESSION['user']['force_password_change'] = 0;
        logActivity($pdo, 'user_password_changed', 'User password changed', null, $user, 'public/account_password.php');
        $message = 'Password updated.';
        $messageClass = 'success';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Change Password</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Change Password</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <section class="card form-card">
      <h2>Update Your Password</h2>
      <p class="form-note">Use at least 12 characters. Your new password must be different from your current password.</p>
      <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
      <form method="post">
        <?= csrfField() ?>
        <label>Current password</label>
        <input type="password" name="current_password" required>
        <label>New password</label>
        <input type="password" name="password" minlength="12" required>
        <label>Confirm new password</label>
        <input type="password" name="confirm_password" minlength="12" required>
        <button type="submit">Update Password</button>
      </form>
    </section>
  </main>
</body>
</html>
