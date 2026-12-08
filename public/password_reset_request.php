<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$message = '';
$messageClass = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $message = 'If an active account exists for that email, an administrator has been notified to reset the password.';

    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $stmt = $pdo->prepare('SELECT id, full_name, email, role FROM users WHERE email = ? AND is_suspended = 0 LIMIT 1');
        $stmt->execute([$email]);
        $account = $stmt->fetch();

        if ($account) {
            $body = $account['full_name'] . ' (' . $account['email'] . ') requested a password reset for a ' . $account['role'] . ' account.';
            notifyRoles($pdo, ['admin'], 'Password reset requested', $body, 'public/manage_roles.php');
            logActivity($pdo, 'password_reset_requested', 'Password reset requested', $account['full_name'] . ' / ' . $account['email'], null, 'public/password_reset_request.php');
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Request Password Reset</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <button type="button" class="theme-toggle public-theme-toggle" aria-pressed="false">Light Theme</button>
  <main class="container login-box">
    <h1>Request Password Reset</h1>
    <p>Enter the email address for your simulation account. An administrator can issue a temporary password.</p>
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <form method="post">
      <?= csrfField() ?>
      <label>Email</label>
      <input type="email" name="email" required>
      <button type="submit">Request Reset</button>
    </form>
    <p><a href="<?= htmlspecialchars(appUrl('public/login.php')) ?>">Return to sign in</a></p>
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
