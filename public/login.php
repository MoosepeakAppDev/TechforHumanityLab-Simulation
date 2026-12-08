<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = null;
$auth = null;
$error = '';
$dbError = '';
$contactErrors = [];
$contactSuccess = '';

try {
    $pdo = getDb();
    $auth = new Auth($pdo);
} catch (Throwable $e) {
  $dbError = 'The site could not connect to the database. Check the installed configuration and MySQL credentials, then try again.';
}
$publicRegistrationEnabled = $pdo ? publicRegistrationEnabled($pdo) : false;

if ($auth && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? 'login') === 'login') {
    verifyCsrfToken();
    $user = $auth->login(strtolower(trim($_POST['email'] ?? '')), $_POST['password'] ?? '');
    if ($user) {
        $redirect = safeLoginRedirect((string)($_SESSION['login_redirect'] ?? ''));
        unset($_SESSION['login_redirect']);
        header('Location: ' . appUrl($redirect ?? ''));
        exit;
    }
    $error = $auth->getLastLoginError() ?: 'Invalid email or password.';
} elseif ($pdo && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'contact') {
    verifyCsrfToken();
    $contactName = trim($_POST['contact_name'] ?? '');
    $contactEmail = strtolower(trim($_POST['contact_email'] ?? ''));
    $contactOrganization = trim($_POST['contact_organization'] ?? '');
    $contactMessage = trim($_POST['contact_message'] ?? '');

    if ($contactName === '') {
        $contactErrors[] = 'Please enter your name.';
    }
    if ($contactEmail === '' || !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
        $contactErrors[] = 'Please enter a valid email address.';
    }
    if ($contactMessage === '') {
        $contactErrors[] = 'Please enter a message.';
    }

    if (!$contactErrors) {
        $stmt = $pdo->prepare('INSERT INTO contact_submissions (full_name, email, organization, message, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $contactName,
            $contactEmail,
            $contactOrganization ?: null,
            $contactMessage,
            $_SERVER['REMOTE_ADDR'] ?? null,
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
        $adminStmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_suspended = 0");
        $notifyStmt = $pdo->prepare('INSERT INTO notifications (user_id, title, body, related_url) VALUES (?, ?, ?, ?)');
        foreach ($adminStmt->fetchAll() as $admin) {
            $notifyStmt->execute([(int)$admin['id'], 'New landing page contact', $contactName . ' sent a contact request.', 'public/contact_submissions.php']);
            bumpUserChanges([(int)$admin['id']]);
        }

        $contactSuccess = 'Thank you. Your message has been received.';
        $_POST = [];
    }
} elseif (!empty($_GET['suspended'])) {
    $error = 'This account is currently suspended. Please see the class instructor for help.';
} elseif (!empty($_GET['expired'])) {
    $error = 'Your session timed out. Sign in again to continue — unsaved report text is kept and will be restored.';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Integrated Security Simulation</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <button type="button" class="theme-toggle public-theme-toggle" aria-pressed="false">Light Theme</button>
  <main class="container landing-shell">
    <section class="landing-hero">
      <div>
        <span class="dashboard-eyebrow">Integrated Security Simulation 3.0</span>
        <h1>Integrated Security Simulation Platform 3.0</h1>
        <p>Students, red teams, and instructors work through live map injects, timed news releases, reports, feedback, chat, and debrief materials from one central portal.</p>
      </div>
    </section>

    <section class="landing-grid">
      <article class="login-box landing-card">
        <h2>Sign In</h2>
        <p>Access the live exercise workspace.</p>
        <?php if ($dbError): ?><p class="error"><?= htmlspecialchars($dbError) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="form_action" value="login">
          <label>Email</label>
          <input type="email" name="email" required>
          <label>Password</label>
          <input type="password" name="password" required>
          <button type="submit">Sign In</button>
        </form>
        <?php if ($publicRegistrationEnabled): ?>
          <p><a href="<?= htmlspecialchars(appUrl('public/register.php')) ?>">Create a new account</a></p>
        <?php endif; ?>
        <p><a href="<?= htmlspecialchars(appUrl('public/password_reset_request.php')) ?>">Request a password reset</a></p>
      </article>

      <article id="contact" class="login-box landing-card">
        <h2>Contact</h2>
        <p>Questions about access, setup, or running an exercise can be sent here.</p>
        <?php if ($contactSuccess): ?><p class="success"><?= htmlspecialchars($contactSuccess) ?></p><?php endif; ?>
        <?php foreach ($contactErrors as $contactError): ?><p class="error"><?= htmlspecialchars($contactError) ?></p><?php endforeach; ?>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="form_action" value="contact">
          <label>Name</label>
          <input type="text" name="contact_name" value="<?= htmlspecialchars($_POST['contact_name'] ?? '') ?>" required>
          <label>Email</label>
          <input type="email" name="contact_email" value="<?= htmlspecialchars($_POST['contact_email'] ?? '') ?>" required>
          <label>Organization</label>
          <input type="text" name="contact_organization" value="<?= htmlspecialchars($_POST['contact_organization'] ?? '') ?>">
          <label>Message</label>
          <textarea name="contact_message" rows="5" required><?= htmlspecialchars($_POST['contact_message'] ?? '') ?></textarea>
          <button type="submit">Send Message</button>
        </form>
      </article>
    </section>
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
