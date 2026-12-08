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
    $password = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    if (strlen($password) < 12) {
        $message = 'Please choose a password with at least 12 characters.';
    } elseif ($password !== $confirmPassword) {
        $message = 'The password confirmation does not match.';
    } elseif (password_verify($password, password_hash('gohokies', PASSWORD_DEFAULT))) {
        $message = 'Please choose a password different from the starter password.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare('UPDATE users SET password_hash = ?, force_password_change = 0 WHERE id = ?');
        $stmt->execute([$hash, (int)$user['id']]);
        $_SESSION['user']['force_password_change'] = 0;
        header('Location: ' . appUrl());
        exit;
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
  <button type="button" class="theme-toggle public-theme-toggle" aria-pressed="false">Light Theme</button>
  <main class="container login-box">
    <h1>Change Your Password</h1>
    <p>Your account was created from the class roster. Choose a new password before entering the simulation.</p>
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <form method="post">
      <?= csrfField() ?>
      <label>New password</label>
      <input type="password" name="password" minlength="12" required>
      <label>Confirm new password</label>
      <input type="password" name="confirm_password" minlength="12" required>
      <button type="submit">Update Password</button>
    </form>
    <p><a href="<?= htmlspecialchars(appUrl('public/logout.php')) ?>">Logout</a></p>
  </main>
  <footer class="site-footer">
    <img class="site-footer-logo" src="<?= htmlspecialchars(appUrl('assets/tech-for-humanity-lab-logo.png')) ?>" alt="Tech For Humanity Lab">
    <strong>Integrated Security Simulation 3.0</strong>
    <span>Copyright Aaron F. Brantly</span>
    <span>Tech for Humanity Lab at Virginia Tech</span>
    <span>School of Public and International Affairs at Virginia Tech</span>
  </footer>
  <script src="<?= htmlspecialchars(appUrl('assets/theme.js')) ?>"></script>
</body>
</html>
